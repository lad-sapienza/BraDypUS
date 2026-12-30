# Changelog

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [5.41.0] - 2026-12-30

### Breaking

- **CORS is set per application; `BRADYPUS_CORS_ORIGIN` is gone.** Its value is not copied. If a front-end on
  another site used it: update, run the database upgrade, then add the origin to each application in
  **Config → App settings** or with `php bin/cors-origins.php <app> <origin>`. The public reads without an
  application (`/api/auth/apps`, `/api/info`, `/api/new-app/status`) now answer any origin.
- **`BRADYPUS_COOKIE_SAMESITE` is gone.** The session cookie is `SameSite=None` over HTTPS for an application that
  lists CORS origins, `Lax` otherwise. `Strict` can no longer be asked for.

### Added

- `GET /api/chart/data?definition=JSON`: the same counts and permissions as the `POST` form. For API keys it
  counts against the read limit instead of the write limit, so a public site no longer spends its 60 writes per
  minute on counts. `POST` is unchanged.

### Changed

- **Accent-insensitive search is a setting of each application** (Config → App settings), not the variable
  `BRADYPUS_ACCENT_INSENSITIVE`. The database upgrade copies the variable's value into every application; until
  then the variable still applies. Applications created afterwards start with it off.
- The Compose files pass `BRADYPUS_RATE_*` and `BRADYPUS_API_MAX_ROWS` to the container: set in `.env`, they used
  to be ignored.

### Security

- **Google/ORCID login sent the access token to any address asked for.** A crafted link could take over the
  account of whoever signed in through it, on applications with OAuth configured. The return address must now be
  the API's own host or one of the application's CORS origins (`origin_not_allowed` otherwise).
- **The password-reset email could link to any site.** The link was built on the request's `Origin` header, so
  anybody could have a genuine email sent to a user with a link to their own site, carrying the reset code.
  `Origin` is now used only when it is the server's own name or one of the application's CORS origins.

### Fixed

- API-key limits (reads, writes, rows written through MCP) are counted per application. Keys with the same
  number in two applications of one instance used to share one budget. Limits by client address still cover
  the whole instance.

## [5.40.0] - 2026-12-26

### Changed

- **`select` and `multi_select` fields now refuse values outside their vocabulary or fixed list** (`not_in_list`),
  through the REST API and MCP as the form already did. `combo_select` stays free text. A value a record already
  holds stays accepted, and a list with no entries refuses nothing. Lists taken from a column or from a lookup
  table, and the CSV import, behave as before. API clients that send other values now get `validation_failed`.

### Fixed

- A field that does not exist no longer hides the other validation errors: they are all reported at once.
- MCP `schema`: `can` follows the application's write and delete switches, not only the user's rights.
- The MCP guide says how a `multi_select` value is written (`;` between values).

## [5.39.0] - 2026-12-26

### Added

- **API keys that belong to a user.** A key can be given to a user: it has their level and groups, and what
  it writes carries their name (history: *User name (key label)*). It is **read-only** unless you untick the
  box. Revoking it leaves the person's web access untouched; a pending or deleted user stops the key too.
  Signing a user out or changing their password does **not** stop their keys. An administrator's key has
  administrator powers (a super administrator's counts as administrator).
- `POST /api/api-keys` takes `user_id` and `read_only`; a read-only key gets `403 key_read_only` on writes.
  Migration **M069** (minor upgrade, existing keys unchanged).

### Documentation

- **Claude connects to the MCP endpoint without OAuth**: a custom connector with an `Authorization` request
  header works on the web, desktop and phone. The guides said it could not.

## [5.38.3] - 2026-12-24

### Added

- **Snow on the login page** from 1 December to 15 January. It does not take clicks and stays off when the
  system asks for reduced motion.

### Changed

- **The history names who made a change.** Version drawer, history page, deleted records, dashboard activity
  and the MCP `history` tool show the user name, or for changes made with an API key the label of the key
  (they showed the user id, `0` for a key). Responses gain `author` and `author_is_key`. The history page can
  be filtered by name or key label.
- **An API key that appears in the history cannot be deleted** (`api_key_has_history`); it can be revoked.

## [5.38.2] - 2026-12-22

### Fixed

- **LAP drawings: the mirrored contour showed what the rim hides.** The underside of an overhanging rim was
  drawn across the projection of the rim. What has another part of the contour farther from the axis at the
  same height is now left out, as seen from outside the vessel; the line jumps level to where it shows again.
  The underside of a preserved base is unchanged. Drawings are drawn on request: nothing to import again.

## [5.38.1] - 2026-12-22

### Fixed

- **Zotero: users who may edit could not pick a library.** `GET /api/zotero/libs` needed admin, so the
  "add reference" dialog of a record had an empty library menu for an Enter user in a writer group (or any
  non-admin editor), while search was open to them. It now follows the gate of search (the right to edit at
  least one table); adding and deleting libraries stays admin only, and the API key is still never returned.
- **A page left open after the session expired looked frozen.** Filters, dialogs and menus that need no server
  call kept opening and closing while nothing loaded; only a reload led to the login. The app now checks the
  token every 15 seconds and when the tab comes back to the foreground, and on expiry sends the user to the
  login of the same application with the notice "Your session has expired". A `401` from the API does the same
  (it used to land on the bare `/login`, losing the application).

## [5.38.0] - 2026-12-21

### Added

- **LAP: the page of the plates and a PDF.** `GET /api/lap/{tb}/sheets` takes `format` (A0 to A4, A0 by default),
  `orientation` (`portrait`, `landscape`), `pdf=1`, which adds `plates.pdf` to the zip (the sheets, one page
  each, in vector form) and `reduce=1`. Every sheet is now exactly the page, with the scale bar at the bottom
  left, instead of as large as its content. A drawing that does not fit the page at the scale of the others is
  left out of the sheets (its row of the index has no `sheet`; still in `drawings/`) or, with `reduce`, drawn
  again at the smallest scale 1:n at which it fits, with a scale bar and a caption of its own. The headers
  `X-Lap-Reduced` and `X-Lap-Oversize` count them. The PDF is written by `rsvg-convert`, now in both Docker
  images (with the Carlito font); where it is missing, `lap_pdf_unavailable`. The export dialog has the new
  choices.

### Changed

- **LAP sheets are exactly the page.** The A0 sheets used to be as large as what was on them (the last one
  shorter, one oversized drawing making a larger sheet); they are now 841 × 1189 mm, all of them.

### Fixed

- The documentation of the LAP plates said that PyPotteryLayout takes no SVG; from its version 0.3.5 it does.

## [5.37.3] - 2026-12-21

### Fixed

- **Saving a record follows the real column, not the declared type.** An empty boolean/number/date field sent
  as NULL to a `NOT NULL DEFAULT …` column (a native PostgreSQL `boolean` declared INTEGER, say) failed with the
  generic "Error. It is not possible to save the data": a NULL on INSERT is now left out, so the default applies;
  on update, clearing such a field is reported as a required field. A column that is `NOT NULL` without a
  default and missing from a new record is reported as required too, even when the configuration does not mark
  it. An empty value in a numeric or date column that the configuration declares TEXT is stored as NULL
  (PostgreSQL refused `''` there). The column types are read from the database (`Record\ColumnInfo`).
- **Database refusals are explained.** A save refused by the database (NOT NULL, UNIQUE, foreign key, CHECK,
  a value the column cannot hold) no longer ends in "Error. It is not possible to save the data": the record
  endpoint answers `db_not_null`, `db_unique`, `db_foreign_key`, `db_check` or `db_invalid_value`, with the
  field's name and label when the database says which (never the value or the SQL), and the app shows them
  translated.
- **The record form knows what the database column demands.** The schema of a table now says, per field,
  `not_null` and `db_required` (NOT NULL, no default, not filled by the server). Such a field gets the red
  asterisk and the "required" check in the form even when the configuration does not mark it. A new boolean
  starts from its configured default, or from "No" when its column cannot be empty: until now the switch showed
  "No" while the field was sent as NULL, and the save failed on a `NOT NULL` boolean.

## [5.37.2] - 2026-12-20

### Fixed

- The sidebar hides the entries the user has no access to (Users, Backup, ...), as the command palette already did, instead of showing them greyed out. A group left without entries is hidden with its title.

## [5.37.1] - 2026-12-19

### Added

- **LAP: a piece drawn again replaces the earlier drawing** (optional, per table, off by default). With the
  same LAP id, exactly, the drawing with the latest creation date is the current one; the others are kept,
  hidden from the record, the sheets and the filters, and listed as previous versions on the record. Computed
  again at every import, so the order of the imports and corrections of ids do not matter. New
  `replace_by_id` setting of `POST /api/config/table/{tb}/lap`, `older` in `GET /api/lap/{tb}/record/{id}`,
  redraw information in the import preview, migration M068 (`bdus_lap_drawings.superseded_by`).

## [5.37.0] - 2026-12-19

### Added

- **LAP drawing style.** Per table, with a live preview: lines, texts, scale bar and layout in millimetres
  on paper, a caption template filled from the record, and metadata inside the SVG (new
  `/api/config/table/{tb}/lap/style`, super administrators).
- **LAP export.** From the list of a table with the plugin, an administrator downloads the drawings of the
  records found, or all of them, as a zip the LAP can read (new `GET /api/lap/{tb}/export`).
- **Exports show that they are working.** A message stays on screen while the server prepares the file
  of an export from a record list; the download of a LAP drawing on the record shows it too.
- **LAP drawings for plates.** From the list of a table with the plugin, the drawings of the records
  found as a zip: large SVG sheets with one group per drawing, one SVG per drawing and a CSV index
  (new `GET /api/lap/{tb}/sheets`, read access).
- **LAP drawings.** A record with imported LAP drawings shows them in one **LAP** section (a click opens a drawing full screen), each with its
  data (diameter, rim / bottom / lid, EVE, dates, source, version), and offers each as SVG at 1:1, 1:2
  or 1:3 (line width and text size the same on paper at any scale, one layer per kind of element), with or without the photo, of which only the cut-out is embedded (new `GET /api/lap/{tb}/record/{id}` and
  `GET /api/lap/{tb}/drawing/{drawing}`, read access to the record).
- **Laser Aided Profiler (LAP) plugin, first part: import.** Activate it on a pottery table, upload the
  zip of a LAP database (JSON only), preview and import: drawings are matched to records by a field you
  choose (with your own suffix rule for several drawings of one object), several seasons can be merged in any order, unmatched drawings wait. The photos of a drawing are
  working material: kept as they are in `projects/{app}/lap/`, not in Files. Excluded drawings can be downloaded as CSV with
  suggestions for misspelt ids; a corrected id is matched, or moves the drawing, at the next import. New endpoints `/api/lap/…` and `/api/config/table/{tb}/lap`, system
  table `bdus_lap_drawings` (migration M065), `lap` flag in `GET /api/tables`. Tried on databases saved by the
  LAP 4.3 and 4.4 (Deposit 1.6.54); not made or endorsed by the authors of the LAP. Include
  `projects/{app}/lap/` in the backups of the server.

## [5.36.4] - 2026-12-18

### Fixed

- The image viewer's rotate/flip buttons were still shown in read mode (5.36.3 hid them with a class the
  viewer library overrides). Now they are hidden in read mode, and **in edit mode they work on the
  file itself**, like the buttons next to the thumbnail: the viewer reloads the rotated image.

## [5.36.3] - 2026-12-18

### Added

- **Rotate and flip images in the record's file list (edit mode).** Four buttons next to each JPEG, PNG
  or WebP image rotate it left/right or flip it horizontally/vertically, and the change is saved to the
  file itself (`POST /api/file/{id}/transform`); cached thumbnails are regenerated.

### Fixed

- The rotate/flip buttons of the image preview only turned the browser's copy and were never saved,
  so they are gone (in read mode and in the preview in edit mode).

## [5.36.2] - 2026-12-12

### Added

- **Hide in the interface**, a switch in the settings of a table or view (e.g. a view meant only for API
  clients): it is left out of menus, search and pickers, stays in the configuration and in group
  permissions, and the API and MCP serve it as usual. `GET /api/tables` and `GET /api/config/tables`
  report it as `hidden`. It is not a permission.

### Security

- A table or view of the database with no configuration could be read through the API by any user
  whose global level grants reading (reader and above), `bdus_users` included: `GET /api/record/{tb}/{id}`
  returned the whole row, password hash and reset token hash among its columns. Only configured tables
  are now served, to every level; any other name is answered with `not_enough_privilege`
  (formerly `unknown_table` on some endpoints). **Update as soon as possible.**

## [5.36.1] - 2026-12-12

### Fixed

- In the sections of a record layout (templates and group layouts), the edit form showed the id instead
  of the name in read-only `user` fields (`#98`), and instead of the label in read-only fields linked to
  another table.

## [5.36.0] - 2026-12-11

### Added

- **`user` field type**, for integer columns that hold the id of a user: the record, the lists and
  the sorting show the name (read-only fields included); exports add a `{field} (name)` column next
  to the id. `creator` and `updated_by` system fields behave the same.
- In editing, a `user` field is a menu with server-side search (id and name only, dormant users
  included, `Name (#id)` for homonyms), optionally limited to the members of a group (`user_group`
  in the field's settings). Save refuses ids of users that do not exist or are outside that group
  (`user_not_found`, `user_not_in_group`), unless the value is unchanged.
- Filters on a `user` field: Is / Is not / Is empty / Is not empty, with a menu of the users that appear
  in the column (`GET /api/search/{tb}/values` answers with `options` for such a field). The record's
  history shows the user's name next to the id (`user_fields`, `user_names` in `GET /api/version/{id}`).

### Changed

- **Migration `M067_creator_fields_as_user`**: the `creator` field of every table becomes a `user`
  field (the name is shown). Only its `type` changes; system tables, non-integer fields and data are
  untouched; idempotent. Apps show *update available* until the minor upgrade is run.
- The user list shows each user's id, in a sortable column.
- Read-only fields linked to another table show the label while editing, not the id.

## [5.35.1] - 2026-12-11

### Fixed

- **Find and replace keeps history.** Every record it changes gets a version with its earlier
  state, saved in the same transaction as the replacement (all or nothing), and can be restored
  from the record's history. A replacement in a plugin table is versioned on the parent record.
  System fields (`updated_at`, `updated_by`) are written, as on a save.
- Find and replace: `affected` is the number of rows actually changed (SQLite and PostgreSQL
  returned every row of the table).

### Changed

- Find and replace refuses the columns that link records together (`id`, and `id_link` of a plugin
  table): new error code `field_not_replaceable`.

## [5.35.0] - 2026-12-10

### Added

- **Database actions.** A super admin can register functions of the
  application's database (PostgreSQL, MariaDB/MySQL) as actions on a table, with the parameters to
  ask for (`/api/config/db-actions`; migration `M066_create_db_actions`). Admins can run an action
  on a record or on every result of a search (`POST /api/db-action/{id}/preview` and `/run`): one
  transaction, a time limit and a limit on the number of records, the earlier state of each changed
  record in its history, and a log of who ran what.
  In the interface: Configuration → Database actions (with function templates to copy) and an
  **Actions** button on a record and on the results of a search. See the guide, *Setup → Database
  actions*.

### Fixed

- **MySQL / MariaDB backups include stored functions and procedures** (`mysqldump --routines`), and
  use the configured database port.
- **Restoring a MySQL / MariaDB backup brings back views and triggers.** Views were silently left
  out and a trigger made the restore fail: the file is now run by the `mysql` client (which must be
  in `PATH`), and routines, views and triggers are created as the application's database user.

## [5.34.1] - 2026-12-08

### Fixed

- **GeoJSON import works again in the interface**: it stopped at "This table has no geodata field
  configured" for every table, because the preview did not say whether the table has geodata.
- **Imports work with large files.** CSV, JSON, GeoJSON and photo archives were limited to one request
  (64 MB). The interface now sends them in pieces (new `POST /api/upload`, up to 2 GB); the preview
  endpoints take the resulting `upload_id`, and still accept the file itself.
- JSON and GeoJSON imports and the CSV preview no longer load the whole file in memory (new dependency
  `halaxa/json-machine`). A JSON file found to be damaged half way imports nothing.
- Imports have no PHP time limit, and the web servers of the images wait up to 15 minutes. **A proxy of
  your own needs the same** (nginx: `proxy_read_timeout 900s`).
- Photo import reads the archive index once and no longer holds each photo in memory.
- Temporary import files belong to the user or API key that sent them and are removed after a day.

## [5.34.0] - 2026-12-07

### Added

- **One-container image `ghcr.io/lad-sapienza/bradypus`** (Nginx + PHP-FPM) with API and interface, and its
  Compose file `bradypus-single.yml`; `BRADYPUS_SERVE_APP=0` serves the API only. The two images and
  `bradypus.yml` are unchanged. Behind a reverse proxy set `BRADYPUS_TRUSTED_PROXIES` to its address.

### Changed

- **The `bdus-api` image serves only `public/`.** Code, `projects/`, `logs/` and `cache/` are outside the
  document root; the map layers in `geodata/` keep their address. Files of the application that could be
  fetched directly from the API container (for example `composer.json`) no longer can. Manual
  installations are not affected.

### Fixed

- Creating an application and the file fallback of record templates no longer depend on the working
  directory of the PHP process.

## [5.33.3] - 2026-12-07

### Changed

- **The API sends the baseline security headers itself** (`X-Content-Type-Options`, `X-Frame-Options`,
  `Referrer-Policy`), so they are present also without the bundled Nginx in front. File downloads carry no
  `X-Frame-Options` of their own. Behind the bundled frontend nothing changes for the browser.

### Fixed

- **The web server no longer serves `logs/` by address** (`bdus-api/.htaccess`), as already for `projects/`
  and `cache/`. The manual installation guide now describes a layout that keeps those folders closed.
- **Large downloads no longer go through PHP's memory.** Original files, image versions and backups were
  collected whole in the output buffer before being sent: memory grew with the size of the file (200 MB file:
  about 430 MB of peak memory in Apache) and a file larger than `memory_limit` (256 MB in the image) could not
  be downloaded at all. They are now sent in chunks (`File\Send`), with memory independent of the size.

## [5.33.2] - 2026-12-02

### Fixed

- **Dashboard:** a chart block no longer grows to the full page width in height; the labels of the edit bar are
  no longer cut on narrow cards; project and group blocks are edited and deleted only from their own tab, not
  from *My dashboard*; deleting a block asks about the block, not about records. The demo seed's saved query has
  the format the application reads.

## [5.33.1] - 2026-12-02

### Fixed

- **Forms offer only the values group rules accept.** With pinned values (`enforce`), lists still showed every
  value and the save then refused it. Restricted fields of the record form and of the file details are now a
  list of the allowed values only (preselected when there is one on a new record; fields filled in by the
  server are not editable). `GET /api/record/{tb}/new` and `/{id}` mark them with `allowed_values` and
  `auto_value`; `GET /api/files?ids=` (one id) with `field_limits`.

## [5.33.0] - 2026-12-01

### Changed

- **Image settings have their own panel: Config → Images.** Max image size, format conversion and the
  derived-image presets (with watermark and cache clearing) moved out of *App settings* and are saved on their
  own. `PUT /api/config/app` now writes only the settings present in the request: before, the ones left out
  (status, language, image conversion…) were reset to their defaults, so a partial save is now safe.

### Added

- **Customisable dashboard.** The home page is a list of **blocks** set per project, per group and per user:
  text (Markdown), shortcuts (a module, or "new record in table X"), a **counter** or a **list** from a saved
  query, a saved **chart** and **recent activity**. Administrators edit the project and group blocks (a block can
  be *locked*: users cannot hide or move it); every user adds their own, hides what they do not need and orders
  the rest (*Customise*). Each block is evaluated with the **viewer's** permissions (row rules included), one request
  per block, so a slow block never holds the others (a *Slow* badge appears above 1 s); a block whose saved query or
  chart was deleted shows "no longer available". Until someone edits it, the dashboard is the old one (welcome text +
  the module cards) and `GET/PUT /api/welcome` keeps working. Limits: 20 blocks per scope, 30 shown. New table
  `bdus_dashboard_blocks` (M064); API under `/api/dashboard` (not exposed through MCP).
- **System fields: `created_at`, `updated_at`, `updated_by` (and `creator`).** A field with `auto` set is
  written by the server and ignores whatever a client sends (always read-only); `updated_*` change only when a
  save changes something, a duplicate gets new values, migrations and imports leave them alone. *Config → (table)
  → Fields → Add system fields* (`POST /api/config/table/{tb}/system-fields`) creates them; the **System field**
  setting turns an existing column into one. For `creator` and `updated_by` the record carries `val_label` (the
  user's name) and `val_user` (`{ id, name }`, plus `email` for administrators); the lists show the name too
  (`"@updated_by"` next to the id, like any lookup) and sort on it.
- **Per-table switch for "Duplicate record".** *Configuration → Tables → (table) → Allow duplicating records*
  (stored as `no_duplicate` in the table config, on by default). When off, the Duplicate button is hidden
  (`metadata.can_duplicate` in the record response) and `POST /api/record/{tb}/{id}/duplicate` answers
  `duplicate_not_allowed`.

## [5.32.2] - 2026-12-01

### Fixed

- **A dropdown field can be emptied again.** Single-choice dropdowns (`select`, `combo_select`) had no way to go
  back to empty once a value was saved. They now show a clear (✕) button, and clearing stores an explicit `null`.

## [5.32.1] - 2026-11-30

### Fixed

- **Chronological Timeline row labels use the table's ID field.** Records were labelled with the first `preview`
  field; they now show `id_field` (the human primary key, e.g. `US012`), falling back to `id`.
- **A thumbnail that cannot be produced no longer shows a broken-image glyph.** When the server answers 404 for
  a thumbnail (an image it cannot decode), the Files cards and table, the record gallery, the file details and
  the delete-files list try the original file and, if that cannot be shown either, a neutral picture icon.

## [5.32.0] - 2026-11-29

### Changed

- **The Files page is the Files table of the data view (#91).** Files are listed under *Data management → Files*
  with the same query bar as every other table: live text search, the **Filters** builder with nested AND/OR
  groups, expert SQL, saved searches and export. A new builder field **Linked records** finds orphans, files
  linked to a table and files not linked to it (`{"links": {"_empty": true}}`, `_nempty`, `_eq`/`_in`,
  `_neq`/`_nin` on `POST /api/records/bdus_files`; compiled to `EXISTS` on `bdus_file_links`, tested on SQLite,
  PostgreSQL and MySQL). Table and cards views are both there (the choice is remembered), with a thumbnail
  column, selection with *Make public* / *Delete*, the details drawer (click a row) and the preview with
  Previous/Next over the files the current query matches. `/files` redirects to the table, which keeps its own **Files** entry in the sidebar
  (outside *Data management*, and in the command palette). The rows of the files table carry `uuid`, `ext`,
  `public`, `is_image`, `links` and the per-file `can_update` / `can_delete`, and the response `file_fields`
  describes the fields; the generic record endpoints still refuse to create or delete a file
  (`files_are_uploaded`, `files_are_deleted_as_files`).
- **The demo seed uses real images.** Seven light CC0 photographs (Met Open Access, 460 KB, credited in
  `tests/api/fixtures/demo/CREDITS.md`) replace a 1×1 PNG, with correct attributions, so thumbnails, preview and
  derived images can be seen working.

### Removed

- **BREAKING for integrators: `GET /api/files` is only a lookup.** `orphans_only`, `public`, `sort_field`,
  `sort_dir` and `ids_only` are gone; it keeps `search`, `page`, `per_page` and `ids` (the "attach an existing
  file" picker, the details drawer and the preview use them). Use `POST /api/records/bdus_files` for lists,
  filters, sorting, `ids_only` and export: orphans are `{"links": {"_empty": true}}`, public files
  `{"public": {"_eq": 1}}`.
- `FilesView.vue` and the translation keys only it used.

## [5.31.0] - 2026-11-28

### Fixed

- **File details drawer (#90).** It now offers **Replace file** (for the files you may change), and the *Public* switch keeps its natural size next to its label instead of filling the width.

- **Edit a file from the record (#89).** In a record's edit mode each file has an **Edit** button that opens the same details drawer as the Files page (all fields, *public*, replace the binary) without leaving the record or losing its unsaved edits. `GET /api/files` accepts `ids` (comma-separated) to fetch exactly those files.
- **Custom fields of files in the details drawer.** The drawer edited every custom field as plain text: a `combo_select`, `select`, vocabulary, lookup or date field showed a bare input. It now uses the same editor as the record form (`GET /api/files` describes each field with its options source, checks and help).

### Removed

- **`printable` field of the files table.** It was a fossil of `public` and nothing ever read it. Migration M063 drops the column and its field configuration; it disappears from `GET /api/files`, `fields=files` on records and `PATCH /api/file/{id}` (a request that still sends it simply has it ignored). Use `public` instead. Run `bdus update` (or `bin/upgrade-app.php`) to apply it.

## [5.30.1] - 2026-11-27

### Fixed

- **Group rules on the files table.** `PUT /api/group/{id}/rules` answered `unknown_table` for `bdus_files`, although the guide and `Auth\FileAccess` provide a rule on the files table (e.g. `public = 1` for a public site). The rule is now accepted and its filter validated against the configured fields of the files table; locks on it are still refused.

## [5.30.0] - 2026-11-27

**Files become a first-class table** (design in `bdus-docs/dev/files.md`). Read this before upgrading:

- **Back up first.** Migration M060 gives every file a random `uuid` and **renames the binaries on disk** from `{id}.{ext}` to `{uuid}.{ext}` (repeatable and safe); the derived-image cache is emptied and rebuilt on demand. Then `bdus update` (or `bin/upgrade-app.php --app <slug>`) and check with `bin/verify-migration.php`.
- **Breaking, addresses:** files are addressed by `uuid` (the integer id is no longer an address) and **`projects/{app}/files/` is no longer served by the web server**. A website or frontend that builds file URLs must use the `uuid` returned with each file and the derived-image route; an original is never sent to anonymous visitors, so a public site needs a **public preset** (e.g. a large WebP) and files marked **public**. Existing files and presets are marked public by M062 so nothing already published disappears; presets of new applications default to `inherit`.
- **Your own proxy** (outer Nginx/Caddy) that forwards `/projects/` must stop forwarding `files/` as well, or it keeps serving files without a login.
- Links of the old kind typed into your data stop working: `bin/files-backfill-uuid.php --app <slug> --scan-urls` lists them.

### Security

- **BREAKING: `projects/{app}/files/` is no longer served by the web server** (Apache `.htaccess`, bundled Nginx template; only `geodata/` is still passed through). Uploaded files are read only through `GET /{app}/api/file/{uuid}` (checked access) and the derived-image address (public only for files marked public with a public preset): an original is never anonymous. Links to `projects/{app}/files/…` placed on other sites stop working; an outer proxy of your own must stop forwarding `files/` as well. Hurl phase 70 asserts the 404.
- **Files now have access control** (files rework, step 2–4). Until now any principal able to edit *some* table could change, replace, reorder or delete *any* file, and any file could be read by anyone who knew its sequential id. Now `Auth\FileAccess` decides: a file is **readable** through a record it is attached to that the principal may read, or through a group rule on the table `bdus_files`; it can be **changed or deleted** through a rule on `bdus_files` or when **every** record it is attached to is changeable (a lock on any of them freezes the file); an **orphan** is reachable only through a rule on `bdus_files`, and its creator has no special right; **attaching** a file also needs to be able to read it; **reordering** a gallery needs every link on a changeable record (and an unknown link is `record_not_found`, no longer silently ignored). Rules on all tables (`*`) and the levels Reader/Writer include `bdus_files`. Migration **M061** makes sure `bdus_files` is a configured table in existing apps. Documented in the files guide, the groups guide and `bdus-docs/dev/groups-permissions.md`.
- **New `GET /{app}/api/file/{uuid}`** sends the original through PHP to a principal who may read it (plain `404` for anything else, `ETag` revalidation, `Cache-Control: private`). Only plain media (images, PDF, text, audio, video) is shown inline; anything that could run (HTML, scripts…) is only ever downloaded; `nosniff` and a sandboxing `Content-Security-Policy` are always sent (`File\Delivery`).
- **Session cookie for the browser** (`bdus_s_{app}`, `HttpOnly`, `SameSite=Lax`, `Secure` over HTTPS): lets `<img>` and links load protected files. It is accepted **only for the GET file download** and ends with the token (expiry, sign-out, revoked sessions); every other request still needs the `Authorization` header. New `BRADYPUS_COOKIE_SAMESITE` (`Lax`/`Strict`/`None`) for a front-end on another site; CORS now also allows `PUT`, `PATCH` and `DELETE` for the listed origins.

### Added

- **Preset access, the `public` flag and switching presets off** (files rework, step 8). Each image preset says **who may be sent it**: `access = public` (anyone, **only for files marked public**) or `inherit` (the default: whoever may read the original, with a token, key or the browser session), and whether it is `enabled`: a disabled preset is served to nobody **without being deleted** (definition and cache kept). The system `thumb` is always listed and cannot be removed or switched off. The new file field `public` (new files start *not public*) decides which files a public preset may show; the files page filters on it and offers *Make public / not public* in bulk. Anything else answers a plain `404`, and the original is never anonymous. The administration screen (*System configuration → App settings → Images*) shows each preset's access and state, with a warning tag on public ones. Migration **M062** keeps what is published today: existing presets, and the built-in `thumb`, become `public`, and M060 already marked existing files public. **Behaviour change:** a *new* preset or an application without stored presets now defaults to `inherit`; before, every derived image was public.
- **Files page: table and cards views** (files rework, step 7). **Cards** are the default view until a person picks another one. A **table** view with a preview column, the configured fields (custom ones included) as columns (a column chooser, sortable headers, in-place editing where you may), and a **cards** view for browsing photographs; the choice and the columns are remembered. **Selection** with bulk *Make public / not public* and *Delete* (only on the files you may change or delete), a **Details** panel with every field, filters *Orphans only* and *Public / Not public*, and per-file `can_update` / `can_delete` so the interface offers only what works. `GET /api/files` gains `fields` (the configured fields, for building columns and forms), `sort_field` / `sort_dir` (a configured column; Previous/Next follows the same order) and `public=0|1`, and searches every configured text field.
- **`bin/files-backfill-uuid.php`**: repairs the file addresses of one application (`--app slug`): assigns a uuid to files that reached `bdus_files` without one (a tool that inserts directly, an old dump) and renames their binaries (`--dry-run` says what would happen); `--scan-urls` lists old-style file addresses typed into text fields, templates and the welcome text (read-only). The work of M060 is now `File\UuidBackfill`, shared with the migration; the migration verifier points to the command.
- **Custom fields on files** (files rework, step 5). The files table (`bdus_files`) is now a configured table: it appears in *System configuration → Tables* as a **system** table (structure fixed: it cannot be renamed, deactivated or deleted, and its system fields cannot be removed, renamed or retyped) and you add your own fields to it from its *Fields* list, with the usual types, checks and vocabularies. They travel in `GET /api/files` (which now returns every configured field, plus `can_update` / `can_delete` for the caller), are written by `PATCH /api/file/{id}` (validated, and **kept in the file's history**, through `Record\Save`), and are searched by the search box. `uuid`, `ext`, `creator` and `id` are never written from a request. The generic record endpoints work on the table too and follow the same access rule; a file row cannot be created (`files_are_uploaded`) nor erased (`files_are_deleted_as_files`) as a record. New error codes `files_are_uploaded`, `files_are_deleted_as_files`, `system_field_not_renamable`; `rename_tb` now refuses every system table.
- **Binaries in `files/` without a row in `bdus_files`** are now reported: the migration verifier (`bin/verify-migration.php`) gets a `file_strays` check (warning, first 20 names), and `bin/files-backfill-uuid.php` gets `--strays` (full read-only list) and counts them in `--dry-run`. Nothing is ever deleted by these tools.

### Changed

- **Files are addressed by a random `uuid`, not by their integer id** (first step of making files a first-class table, design in `bdus-docs/dev/files.md`). `bdus_files` gets a `uuid` column (random v4, unique) and a `public` flag; the binary is stored as `projects/{app}/files/{uuid}.{ext}` and its derived versions are cached and served by uuid: `GET /{app}/api/file/{preset}/{uuid}.{ext}` (the integer id is no longer an address and answers `404`). The integer `id` stays the internal key (links, `PATCH`/`DELETE /api/file/{id}`, sorting). File objects returned by the API (`GET /api/files`, record `files`, upload, link, `ids_only`, `fields=files.uuid`) carry `uuid`. Migration **M060** adds the columns, gives every file its uuid, **renames the files on disk**, empties the derived-image cache (rebuilt on demand) and marks the existing files `public = 1`, so nothing published today disappears; it is idempotent and resumable, and it needs a backup first. **Breaking:** any link to `projects/{app}/files/{id}.{ext}` or to `/api/file/thumb/{id}.webp` outside BraDypUS stops working; take the uuid from the API.
- **Deleting a record no longer deletes its files by surprise.** Until now the files attached **only** to a deleted record were removed with it, silently. Now the delete dialog asks, **for each such file**, whether to *keep* it (it becomes an orphan) or *delete* it (with *Keep all* / *Delete all*), and the **default is keep**. `DELETE /api/record/{tb}/{id}` takes `files` (`"keep"`, `"delete"`, or a map `{fileId: "delete"|"keep"}`) and answers with `orphaned_files` and `deleted_files`; the new `GET /api/record/{tb}/files-before-delete` lists the files the question is about; the MCP tool `records_delete` takes `files` (default `keep`). A file shared with a record that stays is never deleted. **Behaviour change for API clients** that relied on the automatic purge: send `files: "delete"`.

## [5.29.4] - 2026-11-27

### Security

- **`projects/` is no longer served as files** (Apache `.htaccess` and the bundled Nginx template). Until now anything under `projects/{app}/` that exists on disk was downloadable **without logging in**: for SQLite applications the whole database (`db/bdus.sqlite`: users, password hashes, API key hashes, all data), also `export/`, `templates/`, `migrations/` and the derived-image `cache/`. Now only `projects/{app}/files/` (uploaded files, for now) and `projects/{app}/geodata/` (map layers) are passed through; everything else, and the root `cache/`, answers `404`. **If you ran a SQLite application before this release, treat its database as exposed**: change the passwords of its users and revoke/recreate its API keys. If you proxy `/projects/` yourself (outer Nginx/Caddy), apply the same rule there.

## [5.29.3] - 2026-11-27

### Fixed

- **PostgreSQL: a record with an empty integer field could not be saved** (`invalid input syntax for type integer: ""`, shown as "Database error"). An empty value in a numeric (`INTEGER`, `BIGINT`, `SMALLINT`, `NUMERIC`, `DECIMAL`, …), boolean, date or timestamp column is now stored as NULL, as it already was for `DATE` and `REAL`; text columns keep the empty string. It applies to the record form, the REST API, MCP writes (all through `Record\Persist`) and to the CSV import, which wrote empty cells as `''`. When the column cannot be NULL and has no default, the save answers a clear `required` validation error for that field instead of a database error. Documented in the field-types guide, the import guide, the record-lifecycle developer page, `openapi.yaml` and the bootstrap skill.

## [5.29.2] - 2026-11-27

### Changed

- **Relations: a relation between a numeric and a text column is refused** (`relation_type_mismatch`, on create and update, API and DBML import). Such a relation made the "linked records" query compare an id with text: no rows on SQLite/MySQL, an error that stopped the record from opening on PostgreSQL (typical case: a foreign key pointing at the label column instead of `id`). Columns of other kinds (dates, booleans…) are not judged. Existing relations are not touched. Documented in the Relations guide, the DBML guide and `openapi.yaml`. Closes #88.

## [5.29.1] - 2026-11-27

### Fixed

- **Validation report: false errors on columns BraDypUS adds itself.** `bdus_cfg_app.image_presets`, `char_maps` and the four `mcp_*` columns (added by migrations M048, M052, M056) were missing from the `cfg_app` model, so each was reported as "Database column … is not available in the model"; they are now in the model. "Missing db_type" is no longer reported for the system `bdus_*` tables (e.g. `bdus_geodata.geometry`) nor for the `chrono_*` fuzzy-date columns (new apps and new activations now also store their `db_type`).

### Added

- **Validation report: required `id` and `creator`.** Every table must have `id`, and every data table (not a plugin; a SQL view only when writable) `creator`, both as a database column and as a configured field; the report says which of the two is missing.

## [5.29.0] - 2026-11-26

### Fixed

- **Saving a record failed with "Server validation failed for: chrono_label, chrono_period"** (or any other column) on a table whose database has columns that the configuration does not list, typically after deactivating the fuzzy-date plugin (the columns stay, on purpose). The edit form sends back every column of the record and the server refused those as `unknown_field`. Now a payload field that is a real column of the table but not in the configuration is ignored (never written, never validated) and a warning is logged; a name that is not a column of the table is still refused.

### Added

- **MCP: manual links between records** (scope 2 of #87). `records_read` takes `links: true` and returns the manual links of each row; the `links` section of a record in `records_validate` / `records_write` adds and removes links (to a record of any table) in the same transaction as the record, all or nothing, behind the write switch. A link shows on both records, so the key must be allowed to change both; unknown table or record, a pair already linked and a record with itself are refused with a code. The logic moved to `Record\ManualLinks`, shared with the REST endpoints `POST /api/manual-link` and `DELETE /api/manual-link/{id}` (no change to them, except that a record can no longer be linked to itself: `link_with_itself`).
- **MCP: Zotero bibliography** (scope 1 of #87). `records_read` takes `bibliography: true` and returns the Zotero links of each row; the new tool `bibliography_search` lists the Zotero libraries and finds the item to link (needs the right to edit); the `bibliography` section of a record in `records_validate` / `records_write` adds, edits and removes links in the same transaction as the record (all or nothing, behind the existing write switch). Tables without Zotero answer `zotero_not_configured`. The Zotero logic moved to `Zotero\Links`, shared with the REST controller (no change to the endpoints).

## [5.28.2] - 2026-11-25

### Fixed

- **PostgreSQL: the first upload after a migration or import failed with a duplicate key.** Rows loaded with explicit ids (the Directus migration's `bdus_files`, imports, partial restores) did not advance the id sequence, so the next ordinary insert took an id that already existed (`bdus_files_pkey`). Migration M059 moves every sequence that is behind `MAX(id)` up to it, once, on every PostgreSQL application at its next upgrade (`bdus update`, `bin/upgrade-app.php` or the admin login); it does nothing on SQLite/MySQL or when nothing is behind. `Manage::realignSequences()` is the reusable part. The `directus2bdus` file migration now ends with the same `setval`.
- **Text longer than its column: a clear error instead of "Database error".** Validation (`records_validate`, `rs_validate`, REST and UI) now also enforces the length of a bounded database column (`VARCHAR(n)` / `CHAR(n)` on MySQL/MariaDB and PostgreSQL) when the field has no `max_length` of its own; the error is the usual `max_length` one. A value that still reaches the database too long is answered with `db_value_too_long` instead of the generic `error_saved`.

## [5.28.1] - 2026-11-25

### Fixed

- **A select field with both _Values from table_ and _FK table_ could not be saved (since 5.22.0).** The form offered the text of the column and stored it, while the server, since #69, demanded the id of an existing record in the FK table: "Server-side validation failed for: …". A field that sets more than one of the three value sources (`vocabulary_set`, `get_values_from_tb`, `id_from_tb`) now follows the one in force (the first of that list, the order the form and `field-options` already used): with *Values from table* the text is accepted again, with only *FK table* the id is still checked.
- **The three sources are alternatives, and the configuration says so.** Saving a field that sets more than one is refused (`field_source_conflict`, with the sources in `detail`); in the field form, choosing one clears the other two, and a field that already carries two shows a notice asking to keep one. The docs explain how to convert existing text values to ids when moving a field to *FK table*.

## [5.28.0] - 2026-11-25

### Changed

- **Users page: a click on a row opens the edit form.** The pencil stays, and buttons keep their own action. The email is plain text instead of a `mailto:` link, so a stray click no longer opens a mail client.

### Added

- **Move users and API keys from a data level to Enter + group, and back (step 2b of moving data permissions to groups; ).** `POST /api/user/{id}/move-to-group` puts a user at level Writer, Self writer or Reader at level Enter in the system group of the same name; `POST /api/user/{id}/restore-level` undoes it. The same two exist under `/api/api-key/{id}/`, and `POST /api/levels/move-to-groups` moves everyone at once (`dry_run` reports without writing). A move is refused (`not_equivalent`, with the differences) unless the group gives exactly the same access as the level on every table and action; a key that already has its own group is refused (`key_has_group`); a restore is refused if the level was edited after the move (`level_changed`). Admin only; effective immediately. Migration **M058** adds the columns that remember the old level (`bdus_users.legacy_privilege`, `legacy_group_id`; `bdus_api_keys.legacy_privilege`); login and the user list tolerate apps that have not run it yet (`Manage::USERS_LATE_COLUMNS`). In the interface: a *Move to level Enter + group* button on each user and API key at level Writer, Self writer or Reader, a *moved from Writer* tag with *Restore the previous level* once moved, and *Move everyone equivalent…* in the deprecation banner of the Users page, which first shows who would be moved and who would not, and why.

## [5.27.4] - 2026-11-24

### Changed

- **Levels Writer, Self writer and Reader are marked deprecated everywhere they are chosen (step 2a of moving data permissions to groups).** The behaviour does not change. The *Users* page shows admins a banner with how many users and active API keys still use one of them (`GET /api/users` answers `data_levels: {users, keys}` for admins), tags those users *deprecated*, and the API-key form and the built-in levels table carry the same notice. The levels will be removed only when nobody uses them.

## [5.27.3] - 2026-11-24

### Fixed

- **Groups open the same read-only screens as the levels (step 1 of moving data permissions to groups).** *Instance info*, *Vocabularies* and *Widgets* checked only the numeric level, so a user at level Enter in the Reader or Writer group got `not_enough_privilege`. They now accept the level Reader or groups that read every table in full; a group scoped to some tables or rows is still refused (deny by default). *My history* needs one readable table and, for a user at level Enter, lists only the edits of the records their groups let them read; levels Reader and above see the whole history as before.
- **Groups can edit file metadata.** Renaming/describing a file, replacing its binary and sorting a record's files (`File::updateFile`, `replaceFile`, `sortFiles`) needed level Writer. They now need a level or a group rule that allows updating some table, like uploading, linking and deleting files already did.
- **Backups: writers create, admins download.** Listing and creating a backup now needs a level or group that may edit records (a safety copy before a big edit or a find-and-replace). **Downloading** a backup is admin only, as the docs always said: a backup holds every table, beyond group rules and locks. Until now level Reader could list and download backups and level Writer could create them. `GET /api/backups` answers a new `can_download` flag; the Backup menu entry follows the same rule; the download button is hidden when `can_download` is false. Self writers (level 25) can now create backups too; Readers no longer see the module.
- **Charts, Zotero search, Pleiades and the GeoFace colour field open to groups.** `saveChart`, Zotero `search`, Pleiades `search`/`getPlace` and GeoFace `saveColorField` needed level Writer; they now accept a level or a group that may update some table (for the colour field: the table itself).
- **The interface no longer guesses data permissions from the level.** The Harris matrix edit toggle follows what the API says the user may update on that table (level or group); `GET /api/users` `can_write` and duplicating a plugin row use the same table-less gate as the rest. The home page offers *Edit welcome text* only to super admins, who are the only ones the API lets save it (it was shown to every level up to 20).

## [5.27.2] - 2026-11-24

### Fixed

- **A user at level Enter in a data group (e.g. Writer) could not open the data screens.** Menu, command palette and route guard checked only the numeric level, so the user got "Access denied" even though the API allowed the calls. Data screens (data, files, vocabularies, assemblage, charts, history, deleted records, info; import for create/update) now also open when a group rule grants the action on some table. Admin screens are unchanged. The frontend level of *Enter* was 38 instead of 39.

## [5.27.1] - 2026-11-23

### Fixed

- **The `id` field can be shown in the record list.** It was dropped from the list even when listed in a table's preview fields, and was missing from the *Visible columns* menu. It now behaves like any other field: shown when it is in the preview (Config → table) or ticked in the menu. `GET /api/records/{tb}` answers a new `show_id` flag (`fields` still always lists `id`).

## [5.27.0] - 2026-11-23

### Changed

- **Table and field names: up to 63 characters, digits allowed.** The rule for new and renamed names was `^[a-z_]{2,15}$` for fields (client side only) and unchecked for tables. Both are now `^[a-z][a-z0-9_]{1,62}$` (lowercase letters, digits, underscore, starting with a letter; 63 is the PostgreSQL identifier limit) and are also enforced by the API (`add_new_tb`, `add_new_fld`, `rename_tb`, `rename_column` answer `invalid_db_name`). Names already in a configuration are not re-checked.

## [5.26.4] - 2026-11-22

### Fixed

- **Watermark: the text is vertically centred in its box.** The box was measured at the raw font size while the text is drawn smaller, and the text top was offset twice: the box came out too big and the text sat at its bottom edge. Versions already in the cache keep the old look until the preset's cache is cleared.
- **Groups list: filter box.** As in the users list, a filter appears above the list when there are more than 7 groups.
- **API keys: the group select is searchable** (create and edit), so a long list of groups can be filtered by typing.
- **App settings, derived images:** a **Clear cache** button per saved preset (`POST /api/config/image-presets/{name}/purge`, super admin), a confirmation before **Delete** of a preset, a **Cancel** button, and a warning when leaving the page (another section, reload, closing the tab) with unsaved changes.

## [5.26.3] - 2026-11-21

### Security

- **Documentation toolchain: `vite` forced to 6.4.6 (`overrides` in `bdus-docs`), which also brings `esbuild` 0.25.12.** Closes the nine open Dependabot alerts (`vite`, `esbuild`, `launch-editor`), all in development dependencies of VitePress that only matter for `vitepress dev`; the published site is static HTML and the application images are not affected. VitePress 1.6.4 asks for Vite 5, which has no fix; the build, the dev server and the API reference page were checked with Vite 6.

## [5.26.2] - 2026-11-21

### Added

- **`fields=files` on the record list.** Each row can carry the files linked to it (`fields=id,title,files`, or `files.ext,files.filename`, with an alias if you like): `{id, ext, filename, description, keywords, attribution, printable}` in the order of the record view. With `id` and `ext` a public site builds the image address (`/{app}/api/file/{preset}/{id}.webp`) without a second request per record. The files follow the record: a record the user or key cannot read brings none.

- **`sort_nulls=last|first` on the record list.** Where empty values go in the requested sort (PostgreSQL puts them first in a descending sort). Portable on every engine; without the parameter nothing changes.

### Changed

- **An unknown API route answers HTTP 404** (`{"status":"error","code":"route_not_found"}`) instead of 200 `dispatch_error`, for a client that only looks at the status. An anonymous request still gets 401 first.

### Documentation

- REST API guide: a level-30 key reads every table (limiting needs level 39 + a group), the routes to edit, disable, revoke and delete a key (singular `api-key`), the full filter-operator table with the case/accent rules, counts per value (`/api/chart/data`), `fields=files`, `sort_nulls`, vocabularies and file search, the error convention, and where the OpenAPI file is.

## [5.26.1] - 2026-11-20

### Added

- **`visible_if`: ordering comparisons (`>`, `>=`, `<`, `<=`).** Numbers are compared as numbers (`year > 1200`, `year >= -50 and year <= 100`), anything else as text, which suits ISO dates (`date >= '2020-01-01'`). An empty field never satisfies them. Useful for chronology: show a field only from a given year on.

### Fixed

- **MCP / transactional writes on PostgreSQL without PostGIS failed with "Database error".** The spatial-extension probe (`SELECT ST_GeomFromText(…)`) fails when PostGIS is absent, and on PostgreSQL a failed statement aborts the open transaction: inside `records_write` (one transaction around the whole save) every following statement, the UPDATE included, was refused. On PostgreSQL the probe now asks `pg_extension` (cannot fail), and the result is cached per connection.

- **PostgreSQL: a boolean set to `false` through the API or MCP was refused ("Database error").** PDO sent PHP `false` as an empty string, which a `boolean` column rejects (`true` worked). Boolean parameters are now bound as booleans on PostgreSQL.

## [5.26.0] - 2026-11-20

### Added

- **Conditional visibility in record templates (`visible_if`, #83).** A template field, section or accordion panel can carry `visible_if`, a condition on other fields' database names, e.g. `"material = 'ceramic' and period regex '^Roman'"`. Operators `=`, `!=`, `regex`, `in (…)`, `empty`, `not empty`; `and` / `or` (and binds tighter) and parentheses. It is evaluated when the record opens and again, while editing, whenever a referenced field changes. Interface only: a field hidden by its condition keeps its value and is still saved. An invalid expression or an unknown field keeps the element visible (warning in the console). The server refuses a `visible_if` that is not a short single-line text (`invalid_visible_if`) and on plugin items; the template editor has a *Visible if* box on fields, sections and panels.

- **`DATE` and `REAL` database column types (#84).** The *Database type* of a field can now be `DATE` (dates without a time, ISO `YYYY-MM-DD`) or `REAL` (numbers with decimals), besides `TEXT`, `INTEGER` and `TIMESTAMP`. Activating an existing table and importing DBML now record `date` as `DATE` and `float`, `double`, `decimal`, `numeric`, `real` (and `double precision`) as `REAL`, instead of `TEXT`, so the configuration agrees with the real column on PostgreSQL; the DBML export writes them back as `date` and `float`. An empty value written to a `DATE` or `REAL` column is stored as `NULL` (PostgreSQL and MySQL refuse `''` there), in records and plugin rows. No migration: existing applications keep their `db_type`. Note: `REAL` is single precision on PostgreSQL.

- **Accent-insensitive text search, opt-in (#82, #54).** With `BRADYPUS_ACCENT_INSENSITIVE=1` the free-text box and the *contains / starts with / ends with* filter operators ignore accents and case on every engine, including polytonic Greek (`Σερηνε` finds `Σερῆνε`, `perche` finds `perché`). SQLite uses a `bdus_fold()` function registered on each connection (Unicode decomposition, combining marks dropped, lower case), PostgreSQL uses `unaccent` when the extension is installed, MySQL/MariaDB keeps following the column collation. Off by default, and the SQL is unchanged when off: comparing through a function bypasses indexes. If the engine cannot fold (no `intl`, no extension) the search keeps the plain behaviour. The Docker image now includes PHP `intl`. Not covered: select-field suggestion lists, record and file pickers.

- **Vocabularies with a label (#80).** A vocabulary entry can have an optional label next to its value: the value is what is stored (`CER`), the label what people read (`Ceramica`). Forms show the label and store the value; the record view shows the label (`val_label`, one per value for `multi_select`). Entries without a label behave as before, and no stored or exported value changes. The Vocabularies view has a *Label* column (double-click to edit) and an optional label when adding; `POST /api/vocabularies` and `PATCH /api/vocabulary/{id}` accept `label` (blank clears it), `GET /api/vocabularies` returns it, the MCP `vocabulary` tool already returns `{ value, label }`. New migration M057 (`label` column in `bdus_vocabularies`, additive); until it is applied the forms keep working with plain values. Result lists, filters, charts and exports still show the stored value.

### Changed

- **CSV import reads the file one row at a time (#54).** `Import::importData` used to load every row into memory; it now streams a CSV, so the size of the file no longer limits the import. The behaviour is unchanged: one transaction, all-or-nothing, upsert by key (running the same file again updates, never duplicates). A JSON file is still decoded as a whole. The accent-insensitive search half of #54 is #82 (opt-in `BRADYPUS_ACCENT_INSENSITIVE`); resumable, chunked commits were deliberately not done, to keep the all-or-nothing guarantee.

### Fixed

- **PostgreSQL: free search no longer fails when a column declared `TEXT` is a `date` in the database.** The free-text search compared each textual column with `ILIKE`, which does not exist for `date` (`operator does not exist: date ~~* unknown`). On PostgreSQL the columns are now compared as `CAST(col AS TEXT)`, whatever their real type.

## [5.25.0] - 2026-11-18

### Added

- **A strip of special characters under `long_text` and `md` fields, with char maps.** A field can show buttons that insert a character (Greek with diacritics, symbols, short formulas) at the cursor; clicking keeps the focus and the selection, and the insertion can be undone with Ctrl+Z. Inserted text is Unicode NFC. The field setting (`char_palette`, in **Config → Fields → Special characters strip**, only for `long_text` and `md`) is the name of a **char map**, picked from a drop-down. **Config → Char maps** lists them: the built-in ones (today `greek-polytonic`), read only and with a *Duplicate as your own* button, and the application's own, edited as text (characters separated by spaces, or a JSON list or map when the label differs from the inserted text) with a live preview. A long list hides behind a *Special characters* button instead of filling a narrow column. New migration M056 (`char_maps` column in `bdus_cfg_app`, additive); new `GET/PUT /{app}/api/config/char-maps` (super admin). A value written inline in a field's configuration (the first version of the setting) is still understood. The DBML export does not carry the setting, like `def_value` or `max_length`.

### Changed

- **Long suggestion lists come in pages.** In the record form, the options of a field that takes its values from a column (`get_values_from_tb`) or from a lookup table (`id_from_tb`) were all loaded at once, however many. `GET /{app}/api/record/{tb}/field-options` now returns at most `limit` of them (default 100, max 500; the most used values first, lookup records by label) plus `truncated`; the select shows «Partial list: type to search among all values» and, while typing, searches all of them on the server. A list within the limit is unchanged (same order), the value already stored in the record is always kept in the list, and vocabularies and static lists are never cut. New query parameters `limit`, `q`, `include`; `openapi.yaml` documents them (and the field parameter is `fld`).

### Fixed

- **New chart: the table select is enabled again.** On `/charts/new` the route handler always passed an object to the wizard, so the page believed it came from a search and locked the table select (regression since v5.12.0). The table is now locked only when a search really supplies one (`?tb=`) or a chart is being edited.
- **Group-scoped API keys can read the advanced-search field list.** `GET /{app}/api/search/{tb}/config` answered `403 not_enough_privilege` to a read-only key tied to a group (tier 39 + group), because the route was missing from `Router::GROUP_KEY_ROUTES` (`search/{tb}/values` was there). The controller still checks the table against the group's read rules, so only tables the group may read are described. `GET /{app}/api/files` is now open to such keys (and to users limited by group rules) too, but lists only files linked to records they may read, with only those links; orphan files stay hidden.

## [5.24.4] - 2026-11-17

## [5.24.3] - 2026-11-16

### Added

- **`E` opens a record in edit mode.** On the record page, pressing `E` (no modifiers, no field focused, only for users who can edit) does the same as the Edit button, which now shows the hint in its tooltip. The rule lives in `utils/recordShortcuts.js`, with unit tests.

### Fixed

- **Plugin tables follow the same life cycle as any other table.** They could not be deactivated, and once removed from the configuration there was no way to delete them. Now: a plugin table can be deactivated (and reactivated while its parent is active, `parent_table_inactive`); a table whose plugins are still on cannot be deactivated; **Database objects** offers *Delete table* both for a deactivated table and for one that is only in the database. The dialog lists the indexes that go with the table, and the drop also forgets their records in `bdus_cfg_indexes`. The server enforces the order: `DELETE /api/config/table/{tb}` without `keep_data` answers `table_active` while the table is part of the configuration (deactivate it, or use `keep_data=1`, first), `table_has_plugins` while plugin tables are still configured on it, and `not_found` for `bdus_*` names. `POST /api/config/validation/fix` could also drop any table: it is now limited to the `bdus_*` system tables and never drops a whole table.
- **Saving a record with a plugin that has a lookup field failed (`unknown_field`).** A plugin row read from the server also carries the fields of the record its lookup field points at (e.g. `graves_bibliography.graves_id` → all the fields of `graves`). Edit mode sent them all back and the server refused them ("Server validation failed for: graves_bibliography.creator, …"). The edit form now keeps only the fields of the plugin's own schema (`utils/pluginRows.js`, with tests).
- **Config → Fields: the field list was too narrow to read names.** The list was a fixed 230 px and the type badge (`combo_select`…) took a third of each row, cutting names to "cla…". It now scales with the window (250–380 px), shows the type under the name next to the label, and has the full name in a tooltip.
- **Zotero notes are a text area.** The notes of a bibliographic reference were a one-line input, too small for real annotations. In edit mode it is now a text area that grows with its content, and line breaks are kept when reading.

## [5.24.2] - 2026-11-16

### Fixed

- **`_empty` / `_nempty` on numeric columns failed on PostgreSQL.** The operators compared the column with `''`, which PostgreSQL rejects for an integer (`invalid input syntax for type integer: ""`): a filter such as `chrono_from` is empty returned a database error. On a column that is not text (integer, real, date…, and the `chrono_from` / `chrono_to` / `chrono_certainty` columns) they now only test NULL.
- **Validation report aborted on a configured table missing from the database.** The check of fields (`cfgColsHasDb`) asked the database for the columns of every configured table, so one table present in the configuration but not in the database made the whole report fail with `Error on getting column list for table …`. The table is now reported as missing and the report goes on.
- **System columns cannot be deleted.** `DELETE /api/config/table/{tb}/field/{fld}` now refuses `id`, `creator` and `id_link` (`system_field_not_deletable`): it used to remove them from the configuration and drop the real column.
- **DBML export without `id`.** Tables whose `id` is not a configured field (the usual case) were written without the `id integer [pk, increment]` line, so every `ref:` pointed at a column that did not exist and the file was rejected as a syntax error. The export now always writes `id` first.

## [5.24.1] - 2026-11-16

### Fixed

- **Missing UI strings (#79).** Eight translation keys (`created_at`, `copy`, `api_key`, `optional`, `error`, `import_step_config`, `notes`, `value`) were in neither locale file, so raw identifiers showed in the API keys table, Zotero libraries, Import steps and a few toasts. Added to `en.json` and `it.json`, with a frontend test that fails when a literal `t('…')` key is missing from either file.
- **Plugin flags lost on table save.** Activating the fuzzy-date (or osteology / Pleiades) plugin and then saving the table form switched it off again: the form does not post those flags and the save replaced the whole table entry. The save now keeps them.

## [5.24.0] - 2026-11-16

Four additive migrations (M052–M055), applied by the minor update (`bin/upgrade-app.php`, or
`bdus update` / the login prompt). MCP stays **off** in every application until an administrator
switches it on.

### Added

- **MCP endpoint.** `POST /{app}/api/mcp` lets an AI client that speaks the Model Context Protocol
  (Claude Code, Cursor…) work on the database through thirteen generic tools, parameterised by
  table: `guide`, `schema`, `vocabulary`, `records_read`, `aggregate` (counts and breakdowns for
  reports), `resolve`, `history`, `rs_read` (stratigraphic relations of a record) and, to change
  data, `records_validate`, `records_write`, `rs_validate`, `rs_write` (add and remove
  stratigraphic relations, with the same dry run) and `records_delete`. A client sees and changes
  exactly what its API key (level and group) may through the REST API. Writes go through the same
  validation as the interface, need a dry run first (the validate tool returns a token that the
  write tool asks for) and are all-or-nothing per call (50 records at most). An API key may write or
  delete 500 records per hour through MCP (`BRADYPUS_RATE_MCP_WRITE_ROWS`) and a request may not
  exceed 1 MB. Everything is off by default: an administrator enables the endpoint, writing and
  deleting separately, per application, from the new **MCP (AI assistants)** page of the system
  configuration (or `PUT /api/config/app` with `{ "mcp": { "enabled", "write", "delete", "guide" } }`;
  migration M052). User guide: "AI assistants (MCP)" under Setup; developer docs: `dev/mcp`; hurl
  phase 55.
- **MCP prompts.** An administrator can write text templates with arguments ("end-of-season
  report", "context sheet entry") that MCP clients offer to their users (`prompts/list`,
  `prompts/get`), from the "Prompts" section of the MCP page (which can add two example prompts) or
  with `GET|POST /api/mcp-prompts`, `PUT /api/mcp-prompts/order`, `PUT|DELETE /api/mcp-prompt/{id}`
  (super admin; migration M054). A prompt is only text: it grants nothing and MCP clients cannot
  write prompts.
- **The history says who created a record, and where every change came from.** Creating a record
  now leaves a `creation` entry in its version history (who, when; no content, so it cannot be
  compared or restored), and every entry records the channel of the change (interface, API key,
  MCP) and the API key that made it (migration M053). The version history drawer shows the channel
  next to the user. Records created before this release have no creation entry. Stratigraphic
  relations are still not part of the history ([#78](https://github.com/lad-sapienza/BraDypUS/issues/78)).
- **API keys can be edited and switched off.** In Config → API Keys, a key's name, privilege level
  and group can be changed without recreating it (`PUT /api/api-key/{id}`, same rules as creation;
  the change applies from the key's next request), and a key can be disabled and enabled again
  (`POST /api/api-key/{id}/disable|enable`; migration M055 adds `disabled_at`). Revoking stays final
  and now asks for confirmation. The key list works before the migration has run.

### Changed

- **Adding a stratigraphic relation is checked.** `POST /api/record/{tb}/rs` accepted anything:
  records that do not exist, relation codes outside 1–10, a record related to itself, tables
  without the `rs` plugin. It now refuses them (`record_not_found`, `invalid_relation`,
  `relation_with_itself`, `rs_not_configured`). The logic moved to `Record\Rs`, shared with MCP.
- **Record write path moved out of the controller** (no change in behaviour or in the API). What
  `POST /api/record/{tb}` does (access gate, payload shape, enforced values, validation, write) is
  now `Record\Save`, with `Record\Validator` (validation only, never writes), `Auth\WriteGate`
  (may the principal write to this record) and `Record\Delete` for deletions; the table schema and
  the field options sent to clients are `Config\TableSchema` and `Record\FieldOptions`.
  `Bdus\Controllers\Record` only reads the request and calls them, so other entry points can share
  the same rules. Developer docs updated (record lifecycle, lib map).

### Fixed

- **Updating a record could change its `creator`.** `POST /api/record/{tb}` with an `id` took an
  `id` or `creator` from the request body, so whoever could edit a record could hand it to another
  user or forge its author. Both are now dropped on update, as they already were on create.
- **Saving a record that no longer exists** (`POST /api/record/{tb}` with an `id` that is not there)
  answered `success_saved` without writing anything. It now answers `record_not_found`.

## [5.23.1] - 2026-11-15

### Added

- **GeoFace layer panel.** Configured `tiles`/`wms` layers were added to the map but never shown.
  The map now has a collapsible **Layers** panel: a radio list to choose the base layer (built-in
  OpenStreetMap plus every `base` layer in Config → Geoface) and check boxes to switch overlays on
  and off. The choice is remembered per application in the browser (`localStorage`); with no saved choice
  overlays start off and the first configured base layer starts on.

### Fixed

- **GeoFace layers multiplied on every save.** A JSON body that is a list (the layer list of
  `PUT /api/config/geoface`) was merged into `$_POST` twice with `array_merge` (in `Router` and in
  `Controller`), which renumbers and appends: each save doubled the layers. Both now use
  `array_replace`. Regression test in hurl phase 28. Apps already affected keep their duplicated
  layers: remove them once in Config → GeoFace and save.

## [5.23.0] - 2026-11-14

### Added

- **API: `fields` nests related rows in a list (Directus style).** `GET|POST /{app}/api/records/{tb}`
  accepts `fields=id,name,tags.*,cat_ref.name,alias:tags.label`: a plugin table comes back as a list
  under its name (or the alias), a lookup field (`id_from_tb`) is replaced by the referenced row.
  One query per relation, one level, at most 50000 nested rows per response (`too_many_nested_rows`).
  Permissions never widen: plugin rows follow the readable records, a lookup is expanded only when the
  referenced table and row are readable (otherwise the raw id stays). Optional parameter, so responses
  without `fields` are unchanged. First steps of the Directus-style query work (`limit`/`sort`/`offset`
  and geometry follow); see `guide/api`.
- **API: `fields` also nests the inverse of a lookup.** `fields=nome,complessi.nome` on `siti` returns, for each
  site, the `complessi` rows whose `sito_id` points at it (a declared relation; plugin tables and composite
  references are not offered). When a table points at this one through several columns, name one:
  `complessi~sito_id.*`. Only the rows the user or key may read are listed; the key is left out when the table
  is not readable. A table's relation with itself (children of a record) is not offered yet.
- **API: `fields=geodata` adds the record's geometries.** Each row gets a list of `{id, geometry (WKT),
  geojson}` read from `bdus_geodata` (one query per page); `geodata.geojson` / `geodata.geometry` return one
  part, an alias renames the key. Only for tables with geodata enabled (`invalid_parameters` otherwise) and only
  for the rows the user or key may read.
- **API: Directus-style paging, sort and counts on the record list.** `limit` (with `-1` = everything, up
  to a cap of 5000 rows, `BRADYPUS_API_MAX_ROWS`; `truncated: true` when it cuts), `offset`, `sort=a,-b`
  (several fields, `-` = descending), `search` on its own as a fast search, and `meta=total_count,filter_count`
  (a `meta` object, only when asked). `per_page` (max 200), `page`, `sort_field`/`sort_dir` are unchanged and win
  when both forms are sent.

### Changed

- **API: `search` without `search_type` now searches.** It used to be ignored (the list came back unfiltered);
  the app always sends `search_type`, so only a script that sent a bare `search` sees a difference.
- **API: `sort_field=id` works on tables that do not list `id` among their fields** (migrated tables); it was
  silently replaced by the default order.

### Fixed

- **Fast search failed on PostgreSQL for tables with the fuzzy-date plugin.** The search tried `ILIKE` on the
  INTEGER columns `chrono_from` / `chrono_to` (`operator does not exist: integer ~~* unknown`), because their
  field definitions had no `db_type`. The search now skips the INTEGER chrono columns whatever the stored
  config says, so apps activated earlier are fixed without a migration; new activations declare the type.
  SQLite and MySQL were not affected.
- **OpenAPI: the record list response described `tb`, `page` and `limit` keys that were never sent**; it now
  lists the real ones (`fields`, `truncated`, `meta`).
- **Skill `bradypus-bootstrap`: `?limit=500` read 500 ids but the API returned 30** (it ignored `limit`); it works now.

## [5.22.3] - 2026-11-14

### Changed

- **Record view: the full-screen image viewer steps through the record's images.** Opening an image from a
  record with several now shows previous/next arrows (and the ← → keys), instead of having to close it and
  open the next one. Works in read and edit mode.
- **Dependency maintenance** — routine minor/patch bumps, no behaviour change:
  - `bdus-api`: `intervention/image` 4.4.0 → 4.4.1 (`composer.lock` only; fixes media-type detection in
    the GD driver).
  - `bdus-app`: `cytoscape` 3.34.4 → 3.35.0, `cytoscape-dagre` 4.0.1 → 4.1.0, `maplibre-gl` 6.16 → 6.17,
    `marked` 18.1.2 → 18.2.0, `vue` 3.5.44 → 3.5.45, `vue-router` 5.4 → 5.5, `vite` 8.3.5 → 8.3.8 (and
    their transitive dependencies). Unit tests and build pass; the map and the graphs were not checked by hand.

## [5.22.2] - 2026-11-14

### Fixed

- **Record view: the "Auto" column choice is remembered.** Choosing 2, 3 or 4 columns was saved in the
  browser, but Auto removed the saved value, so the next visit fell back to 3. Auto is now stored too.
- **Config: fields can be reordered**. The field list had no way to change the order (documented,
  never implemented). A handle on each field (mouse and touch) now reorders them; the order is what
  RecordView uses when a table has no template. New `POST /api/config/table/{tb}/fields/sort`
  (`sort` must list every field once). Not available for SQL views.
- **Config: tables can be reordered on touch devices** (#76). The sidebar list used native HTML5
  drag and drop, which touch screens do not fire; it now uses SortableJS (mouse and touch), with a
  larger drag handle.
- **Config: field editor usable on phones.** The field list and the field form shared a split that
  clipped the form (Save was off-screen). Below 768px they now take turns: tap a field to edit it,
  Back/Cancel returns to the list; row actions stay visible without hover.

## [5.22.1] - 2026-11-14

### Fixed

- **`bin/upgrade-app.php` (and `bdus app upgrade`) now record the new version when a release has no
  migrations.** The login page's "update available" tag compares the version in `config.json` with the
  running code, but only `Migrate::run()` wrote it, and that ran only with a pending migration. After a
  release without migrations (5.22.0) every app kept the tag and the command answered `up-to-date`
  without clearing it (a login did, once per app). Now such an app is `pending (0)` in a dry run and
  `upgraded (0)` after a real run, which stamps the version; `Upgrader::apply()` does the same.

## [5.22.0] - 2026-11-14

### Added

- **Server-side values on create: `$NOW`, `$TODAY`, `$KEY_ID`** (#73). A Create rule of a group can pin a
  field to the date and time of the request, to its date, or to the id of the API key that made it: the
  server fills the field and refuses a different client value. For a public form that writes through an API
  key this records when a record arrived and which key sent it, without trusting the form. Not available on
  Update or in filters; `$KEY_ID` grants nothing to people (they have no key). Guide: *Groups → Values the
  server fills in*.
- **Retention: `bin/purge-records.php`** (#72). Deletes, or anonymises (blanks chosen fields), the records of a
  table dated before today − N days, **and their version history**, which otherwise keeps every old value
  (a deleted record stays whole in `bdus_versions`). A date field of the table is the age reference; plugin
  rows, links, relations and map data go with a deleted record; files are unlinked, not removed from disk.
  Dry run unless `--yes`; idempotent, so it can be scheduled. Guide: *Deploy → Deleting old records*.

### Fixed

- **Docs (#74):** the groups guide now explains that a "my records" rule does not stop a member from handing a
  record over, and how to pin the owner field on Update.
- **`POST /api/record/{tb}` checks the payload before writing** (#67–#71):
  a required (`not_empty`) field left out of a **new** record is refused, not stored empty (#67);
  a body that is not valid JSON, or a new record with an empty `core`, is refused instead of creating
  an empty row (`invalid_json`, `parameter_missing`; the hurl phase 09 insert that sent no `core` was
  one of these) (#68); a lookup (`id_from_tb`) id that does not exist in the target table is refused
  (`fk_not_found`; an old record that already holds a dangling id can still be saved while the field is
  unchanged) (#69); an array or object where a plain value is expected is refused (`invalid_type`) instead
  of being stored as the text "Array" (#70); when a later step fails on create (plugin rows), the new
  record is removed again instead of staying behind (#71). The names the client uses for fields and
  plugin tables must be those of the table (`unknown_field`, `unknown_plugin`), and a new plugin row is
  always linked to the record being saved (a client-sent `id_link` is ignored).

### Security

- **API keys are no longer accepted in the query string (`?api_key=`).** The key ended up in web
  server and proxy access logs. Send `Authorization: Bearer <key>`. A client still using the query
  form now gets 401.
- **Rate limits on API-key traffic and failed logins.** Per key (writes 60/min, reads 300/min), per
  client address (120/min for API-key requests, 60/min for rejected credentials, 30 failed logins per
  15 min on top of the per-account lockout). Over the limit: HTTP 429, `Retry-After`, code
  `too_many_requests`. People signed in with a JWT are not limited. Tune with `BRADYPUS_RATE_*`
  (`0` = off); behind a reverse proxy set `BRADYPUS_TRUSTED_PROXIES` so clients are told apart by
  `X-Forwarded-For`, otherwise every request shares the proxy's address (the Compose files already
  trust the private ranges, which covers the bundled frontend container). Counters are small files in
  `cache/ratelimit/`: no migration. Guide: *Deploy → Environment variables*.

## [5.21.0] - 2026-11-08

### Added

- **Apps can be upgraded without an administrator: `bin/upgrade-app.php`.** After a release with new
  migrations an app stayed "upgrade pending" until an administrator logged in and confirmed, and until
  then ordinary users could not enter. `php bin/upgrade-app.php --app <slug>` (or `--all`, `--dry-run`,
  `--json`) applies the pending **minor** migrations from the command line, through the same code as
  `POST /api/upgrade/minor` (the new `DB\System\Upgrader`, which refuses a major upgrade). With `--all`
  each app runs in its own process, so one failing app never stops the others; the result is also
  written to that app's own log. An app that needs the **major** (v4 → v5) upgrade is reported and left
  alone. Exit code: 0 ok, 1 an app failed, 2 bad invocation, 3 an app needs the major upgrade. It takes
  no backup. In bdus-ops, `bdus update` now runs it after the new version is healthy (`--no-migrate` to
  skip), and `bdus app upgrade [instance|all] [--dry-run]` does it on demand. The admin login flow is
  unchanged. Guide: *Install → Updating BraDypUS*.

## [5.20.0] - 2026-11-08

### Added

- **Record layouts per group.** A group can name, per table, the templates (record layouts) its
  members must use: with one the template menu disappears, with several the menu lists only
  those (no "default layout" entry), with none nothing changes. Templates of several groups are
  united; admins and super admins are never restricted. The server applies it: `GET
  /api/record/{tb}/templates` returns only the allowed list with `assigned` and `locked`, and
  `GET /api/record/{tb}/{id}` replaces a template that is not allowed with the first allowed one.
  Set in *Users → Groups → Record layouts* or with `PUT /api/group/{id}/layouts`; renaming or
  deleting a template updates the groups. Migration M051 adds `bdus_groups.layouts` (JSON, nullable):
  nothing changes until an administrator assigns a layout. **It is an interface convenience, not a
  permission**: a field a layout leaves out remains readable through the API, search, filters and
  export, and the group rules stay the only authority. Not in this release: template inheritance,
  a different layout for create vs edit, by record state, list columns per layout.
  Guide: *Setup → Record layouts per group*.
- **Field options in templates: `label`, `readonly`, `hidden`.** A field item of a template (core
  fields, also inside accordion panels) can show a different label, be shown without an editor, or be
  left out. Validated on save (wrong type or on a plugin item: refused), editable in the template editor
  (Label / Read-only / Hidden per field). **Interface only**: the server does not read them, so a
  field a template marks read-only can still be written through the API when the group's rules allow it.
  Used with record layouts per group, they give each profile its own form.

## [5.19.0] - 2026-11-07

### Added

- **Text watermark on derived images (#62).** A preset can carry an optional `watermark`: a text
  template (`© {{attribution}}` — the placeholder is the file's attribution, so one record can hold
  images with different credits; plain text is allowed too), position (3×3 grid), text colour,
  background box (or none), opacity, margin and font size as percentages of the shorter side. It is
  burnt into the derived versions only; the original is never touched. Files without attribution get
  no watermark when the template uses the placeholder. The text is validated when the preset is saved
  (≤ 200 characters, no control characters, only `{{attribution}}` as placeholder) and sanitised again
  at render time. One bundled font (DejaVu Sans, licence in `lib/Image/fonts/`); custom fonts are out of
  scope. Editing the file's attribution or the preset's watermark regenerates the versions. Config UI:
  *System configuration → App settings → Images*. A watermark does not protect the original when the
  original is public.
- **Groups, parametrised rules (#51).** Rule filters now know `$CURRENT_GROUPS` (ids of the
  user's groups) and `$GROUP.<name>` (the value(s) of a group *attribute*, united over the
  user's groups); a list turns `_eq`/`_neq` into `_in`/`_nin`. One rule such as
  `site = $GROUP.site` replaces a near-identical rule per group. An unknown variable, or an
  attribute no group of the user sets, makes the rule grant nothing.
- **Groups, server-enforced values.** `create` and `update` rules can carry an `enforce` map
  (`{field: value | variable | list}`): the server accepts only those values for those fields
  (`value_not_allowed` otherwise), whatever the client sends, on record save, duplicate and
  import. On create an empty field is filled in when a single value is possible. A user in
  several groups may use any of their groups' values, never an invented one. Admins and a
  level that already grants the action on every table are not restricted; a rule without
  `enforce` restricts nothing.
- **Default groups, and rules for every table.** A group rule can now be written for `*`: every
  data table, new ones included. Migration M050 creates three groups made of such rules —
  **Reader** (reads everything), **Writer** (reads, creates, updates, deletes everything) and
  **Self writer** (reads and creates everything, updates and deletes only the records the user
  created) — which give a user at level *Enter* what the data side of levels Reader, Writer and Self
  writer gives. The three behave identically to their levels in every operation tested
  (records, plugin rows, relations, links, files, geometries, import; same answers and same
  rows, on a differential test and over HTTP on all three engines). The same test found
  **12 operations where level 25 (Self writer) did not do what it documents**, now fixed:
  a self writer could add plugin rows or geometries to *other people's* records, and was
  refused the dependants of their *own* records (erasing plugin rows, stratigraphic
  relations, manual links, file links and files, geometries, import). Nobody is assigned and
  levels are untouched, so nothing changes until an admin puts a user in one of them. Admin
  and super admin stay levels: they also gate configuration, users, backups and the lock
  bypass. The permissions grid keeps (and shows a note for) the rules it has no row for.
  The three groups are **system groups** (`bdus_groups.is_system`, added by M049): they cannot
  be renamed, changed or deleted by anyone, super admins included (`system_group`); only their
  members can be chosen. New read-only tool `bin/groups-equivalence.php --app <slug>`: for every
  user at level 30, 25 or 20 it checks that the same user at level *Enter* in the equivalent
  group would see and change the same rows on every table, and lists differences, missing
  groups and API keys without a group. Nothing is written.
- **Deprecated:** the data side of privilege levels 20 (Writer), 25 (Self writer) and 30 (Reader)
  in favour of the system groups of the same name (level *Enter* + group). Nothing changes
  and nothing is removed; removal needs a clean comparison on real data, a tool to move users
  with a way back, and a release with both. Super admin and Admin are not affected.
- Groups have optional *attributes* (Users → Groups); the permissions grid has a "pinned
  values" button on Create and Update. Schema migration M049 adds the nullable
  `bdus_groups.attrs` and `bdus_group_rules.enforce` columns (minor upgrade, applied at the
  next admin login); until then rules keep working as before.

### Changed

- **OpenAPI spec cleaned up (#49, partial).** `openapi.yaml` now lints clean (`redocly lint`: 0 errors,
  0 warnings, down from 6 errors and 210 warnings). Every one of the 198 operations has a unique
  `operationId` (`<method><CamelCasePath>`, e.g. `postAuthLogin`; client generators will use these
  names, so they should not change), the OpenAPI 3.0 `nullable` is replaced by the 3.1
  `type: [..., "null"]`, the public operations document the `404` for a wrong URL shape
  (`WrongPathShape`), and the `localhost` server entry became a note. The one remaining exception, the
  OAuth callback that answers with a redirect, is declared in `.redocly.lint-ignore.yaml`. A new
  `OpenApiHygieneTest` keeps it that way (unique ids, a 2xx and a 4xx per operation, no `nullable`).
  The field-by-field audit of request and response schemas against the controllers is still open.
- `tests/api/demo-schema.dbml` now starts with a notice: it is a historical design specification, read
  by no code, and several of its annotations (`bdus:ui`, `check`, `readonly`, `hidden`, …) are not
  imported by the DBML importer; `guide/setup/dbml.md` is the reference. Closes #48.

## [5.18.0] - 2026-11-07

### Added

- **Files, attribution.** Each file has a new optional *Attribution* field (credit or licence
  line, e.g. "© Jane Doe, CC BY 4.0"), editable in the file manager, searchable, and shown
  under the image in the record's file gallery. Schema migration M047 adds a nullable
  `bdus_files.attribution` column (minor upgrade, applied at the next admin login); existing
  data is untouched.

- **Files, derived images (presets).** Smaller versions of images, generated the first time
  they are requested and then cached in `projects/{app}/cache/`. Presets (name, width and/or height,
  *cover* = exact crop or *inside*, WebP/JPG, quality) are defined in *System configuration → App settings → Images*; `thumb`
  (200 × 200 *inside*, WebP) always exists and is used by the file gallery and the file manager. Public
  route `GET /{app}/api/file/{preset}/{id}.{webp|jpg}`; any failure is a plain 404. Versions are
  deleted when the file is replaced or deleted, its metadata changes, or the preset changes;
  `cache/` is excluded from backups. Schema migration M048 adds `bdus_cfg_app.image_presets`
  (minor upgrade, applied at the next admin login). Closes #57.

## [5.17.2] - 2026-11-06

### Changed

- **System configuration, field editor.** Read-only, hidden and default value now come
  before a *Validation* fieldset (Checks, Max length, Min/Max value, Regex pattern), then help
  text and widget. `range` and `regex` are no longer offered as checks: Min/Max value and
  Regex pattern apply as soon as they are filled in (they always did). The *Fields* guide
  now matches the form.
- **System configuration, layout.** The page no longer scrolls as a whole: the section/table
  list, the field list, the field editor and the table settings scroll independently, so
  opening a field far down the list shows its form from the top. Save / Cancel of the field
  editor sit in its title row and stay visible.
- Clicking a table name in the configuration sidebar opens its settings (the settings icon
  is gone; the fields icon stays).

### Fixed

- The "is required" message of the field form was shown as the raw key (`is_required`).

## [5.17.1] - 2026-11-06

### Added

- **`real` field check.** A field with `check: real` accepts whole and decimal numbers
  (`10`, `10.5`, `-0.25`; dot as separator, no comma, no exponent), while `int` stays
  strictly whole numbers. Enforced in the form and on the server, listed in the field
  configuration and documented in *Fields*.

### Changed

- The record form had two copies of the same field-validation rules (`FieldEditor.vue` for
  the inline message, `RecordView.vue` for the pre-save gate). They now share
  `utils/fieldValidation.js`. The server-side validation stays authoritative.
- The generic `int` message now says "whole numbers" instead of "numeric values".

## [5.17.0] - 2026-11-06

### Added

- **Activate tables and views that already exist in the database (API).** Three new
  super-admin routes: `GET /api/config/db-objects` lists the tables and views that are not
  in the configuration (and why one cannot be activated), `GET /api/config/db-objects/{name}`
  previews the activation (fields with types deduced from the SQL types, foreign keys already
  in the database, the SQL of a view), `POST …/{name}/activate` writes the configuration —
  never any DDL. A view needs an `id` column, and a writable one also a `creator` column;
  a registered view is flagged `is_view` and cannot be altered (`view_not_alterable`).
  `getTableList` / `getTableConfig` expose `is_view` (and `view_sql`).
  In the app: a new *Database objects* section in the system configuration lists them,
  previews what would be created and activates them; a registered view shows a *view* badge,
  its SQL (read-only) and no longer offers rename, add/rename/delete field, indexes or the
  system plugins, and its *delete* becomes *Remove from configuration*. (#53)
- **Writing through SQL views.** A registered view that the database cannot write
  (`view_writable = none`) refuses `saveRecord` with `view_read_only`, and `can()` /
  `tableAbilities()` report no create/update/delete on it for anyone, so the interface can
  hide the buttons. A writable view works like a table, history and locks under the view's own
  name; on SQLite the id of a record created through the view is read inside the write
  transaction, because `lastInsertId` is stale there (PostgreSQL and MariaDB checked on live
  servers). Foreign keys, indexes and the fuzzy-date / osteology / Pleiades / radiocarbon plugins are
  refused on views (`view_not_alterable`). (#53)
- **Re-check how a SQL view can be written.** The way a registered view can be written is probed when it
  is activated, so adding `INSTEAD OF` triggers afterwards left it read-only until it was removed and
  activated again. `POST /api/config/table/{tb}/view-writable` re-reads it and updates `view_writable`,
  leaving the rest of the configuration alone (a writable view still needs `creator`). In the view's
  settings: its state (read-only / writable), why a view is read-only, and a *Re-check how it can be
  written* button. The guide now states the support per engine (SQLite: read-only unless the user adds
  triggers; PostgreSQL and MariaDB: simple views are writable natively) and gives an example of the
  triggers. (#53)
- **Table life cycle (API).** `PUT /api/config/table/{tb}/active` switches a table off or on:
  a deactivated table keeps its configuration but the application behaves as if it were not
  there (it is left out when the configuration is loaded, so relations to it are ignored too);
  it is listed in `GET /api/config/db-objects` as `inactive`, and activating it brings the saved
  configuration back untouched. `DELETE /api/config/table/{tb}?keep_data=1` removes only the
  configuration — the table, its rows and its foreign keys stay in the database and can be
  activated again; without `keep_data` the table is dropped, as before. Plugin tables and
  tables that have plugins cannot be deactivated on their own (`table_not_deactivable`).
  In the app: a table's danger zone offers *Deactivate* and *Remove from configuration*; a
  deactivated table appears in *Database objects* with *Reactivate*, *Remove from configuration*
  and — the only irreversible step, asking for the table name — *Delete table*. (#53)
- **SQL views in DBML.** A table marked `bdus:view=1` is *activated*, never created: the view must
  already exist in the database (`view_not_found` / `not_a_view` / the activation rules otherwise),
  its fields come from the database, and only the table-level settings the DBML states
  (`bdus:label`, `bdus:preview`, `bdus:order`, `bdus:id_field`) are applied on top. A `ref:` from
  or to a view is skipped with `ref_view_not_allowed`. The export writes `bdus:view=1` for views.
  A table that was deactivated keeps its name: DBML import refuses to reuse it. (#53)
- **Validation report: tables and SQL views.** A registered view must still be a view (and a table
  still a table), keep its `id` column, and the way it can be written (`view_writable`) is compared
  with the database; the field alignment hints for a view say what to do about a changed view. (#53)
- `Inspect::listObjects()` and `Inspect::foreignKeys()` on SQLite, MySQL/MariaDB and PostgreSQL,
  tested against live PostgreSQL and MariaDB. (#53)

### Fixed

- **Run SQL no longer drops statements silently on SQLite.** A string with more than one statement
  (`CREATE VIEW a …; CREATE VIEW b …`) ran the first one and ignored the rest, with a "success"
  answer; PostgreSQL and MySQL/MariaDB already refused it. Now every engine answers
  `error_free_sql_run` and executes nothing. A trailing `;`, semicolons inside strings, comments,
  `$$ … $$` bodies and the `BEGIN … END` body of a trigger are not counted as statement ends
  (`DB\SqlStatements`). (#60)
- **Tests now run on a database-backed configuration, like production.** `BdusTestCase` imports
  the JSON files of `tests/fixtures/cfg/` into the `bdus_cfg_*` tables (as migration M011 does) and
  never writes them again; the snapshot/restore workarounds of some test classes are gone. As a
  safety net, `Config` in files mode refuses to write under `tests/fixtures/` (`ConfigException`).
  The file-based configuration (`Config\ToFiles`, `Config\Load`, the `useDb` branches and that
  guard) is marked as legacy in the code: it can go when upgrading from v4 is no longer supported.
  (#59, partial)
- **Removed the dead `backlink` (singular) configuration path.** The config loaded `tables.{tb}.backlink`
  from the `bdus_cfg_tables.backlinks` column, but nothing ever read it: the code and the UI use
  `backlinks` (plural), which has always been stored in the `extra` JSON. Config loading, saving
  and migration M011 no longer touch the column (left in the schema, unused); no data migration
  and no change in behaviour. (#59)

## [5.16.8] - 2026-11-05

### Fixed

- **Run SQL on MySQL / MariaDB answered an error for a statement that had worked.** `CREATE VIEW`,
  `CREATE TRIGGER`, `DROP VIEW` and the other DDL statements commit by themselves on these engines,
  so the final `commit` of the wrapping transaction failed with "There is no active transaction" and
  the module reported `error_free_sql_run` although the view or trigger had been created. It now
  commits only if a transaction is still open (`DB::inTransaction()`). Covered by a test on SQLite,
  PostgreSQL and MariaDB and by the hurl phase 48. (#53)
- **Schema changes on a registered SQL view reported success but changed nothing.**
  Add / rename / delete field and rename table on a view now answer
  `view_not_alterable` before touching configuration or database; deleting a registered
  view only removes its configuration and leaves the view in the database.
  `Inspect` gains `isView()`, and is now consistent across engines: `tableExists()` is
  true for tables *and* views (SQLite used to ignore views, MySQL did not filter on the
  current schema), `getAllTables()` lists base tables only (MySQL used to include views). (#44)
- **`openapi.yaml` was not valid YAML and referenced responses that did not exist.**
  A description with an unquoted `: ` (added in 5.16.6) made the file unparseable;
  `#/components/responses/{Error,Unauthorized,Forbidden,NotFound,SimpleSuccess}` were
  referenced 42 times but never defined. They are defined now.

### Documentation

- New guide page *Database objects* (activating existing tables and views, and the three ways to
  take a table out of use); *SQL views as tables* rewritten around the registration from the
  interface, the read-only / writable distinction and the history kept under the view's name;
  *DBML* (`bdus:view=1`), *Validation* and the developer pages (`Inspect`, table life cycle, the
  limits of `--db=` for PHPUnit, the `Config` file fallback). `llms.txt`, `guide/evaluate.md` and
  the `bradypus-bootstrap` skill know about it, and tell an assistant never to call the dropping
  `DELETE /api/config/table/{tb}` without the user's consent. (#53)
- `openapi.yaml`: every authenticated operation (179) declares the `403` an API key
  gets when it lacks the privilege (the same refusal is HTTP 200 with a JWT). Before,
  only 8 did. `OpenApiParityTest` now fails on a referenced but undefined response. (#47)
- New guide page *Accents, case and indexes*: what text search ignores on SQLite,
  MySQL/MariaDB and PostgreSQL, accent-insensitive search with `unaccent`, indexes
  for long texts (`pg_trgm`). (#47)
- *Login & authentication* and *Users*: the email address of an account is always
  required, but email **sending** is optional; what works and what does not without
  it. (#47)

### Changed

- **Admin screens are no longer reachable by URL without the privilege.** Typing e.g.
  `/{app}/users` or `/{app}/config` as a lower-privileged user used to show the
  screen (the API refused every call anyway). The router now applies the same
  `minPrivilege` as the navigation menu (`commands/navItems.js`) and redirects to a
  new "Access denied" page. UX only, not a data exposure. (#46)

## [5.16.7] - 2026-11-05

### Fixed

- **Saved dark/light preference ignored right after login.** The theme was read once
  at page load, from the neutral bucket of `/login`; the application's own saved
  choice only applied after a full reload. It is now re-read when the application in
  the URL changes.

### Changed

- **Dependency maintenance** — routine minor/patch bumps, no behaviour change:
  - `bdus-api`: `intervention/image` 4.3.5 → 4.4.0 (`composer.lock` only).
  - `bdus-app`: `chart.js` 4.5.1 → 4.6.1, `maplibre-gl` 6.15 → 6.16, `marked` 18.1.1 → 18.1.2,
    `vite` 8.3.4 → 8.3.5 (and their transitive dependencies). Charts and GeoFace checked by hand.

## [5.16.6] - 2026-11-05

### Fixed

- **Record links redirected to `/charts` after visiting the charts page.** The route
  watcher in `ChartsView` was created after an `await`, so it outlived the component
  and treated the record id of `/:app/record/:tb/:id` as a chart id. It is now
  registered synchronously and ignores non-charts routes.
- **Deleting an already-deleted record no longer reports success.** `DELETE
  /api/record/{tb}/{id}` answered `all_record_deleted, deleted: 1` for an id that no
  longer existed; it now answers `no_record_deleted` (or counts it as failed in a
  batch). Unknown table names are rejected too. (#45)
- **Database rule messages reach the user.** A message raised on purpose by a
  trigger (`SIGNAL SQLSTATE '45000'` on MySQL/MariaDB, `RAISE EXCEPTION` on
  PostgreSQL) is returned by record save as `code: db_rule_violation` with the
  message in `detail`; the app shows it (translating it when it is a known
  locale key). Every other database error, e.g. constraint violations, stays the
  generic `error_saved` with no SQL text. SQLite trigger errors are not covered. (#43)
- **A freshly created app no longer has pending migrations.** `CreateApp::createAll()`
  (used by `bin/create-app.php` and `POST /api/new-app`) now runs `Migrate::run()`
  at the end, so non-admin users can log in right away instead of getting
  `upgrade_pending` until an administrator applies a minor upgrade. (#42)

## [5.16.5] - 2026-10-31

### Fixed

- **Large exports no longer exhaust memory (streamed row by row).** `GET /api/records/{tb}/export` used to load
  the whole result into one PHP array and render the whole file as a string, so a
  table of ~120,000 records with long texts exhausted a 256 MB `memory_limit` (and
  the XLSX failed even with 1 GB). Rows are now read through a new
  `DB::queryIterate()` (SQLite row by row, MySQL/MariaDB unbuffered, PostgreSQL
  server-side cursor) and written as they come: CSV and JSON go straight to the
  response, XLSX is built in a temporary file (sheet XML on disk, no new
  dependency). The files are byte-identical to before. An XLSX with more than
  1,048,575 records (the worksheet limit) now stops with an error instead of
  producing an invalid file. A failing query or an empty result is still reported
  as an error before any byte is sent.
- **A save refused by the database no longer leaves a snapshot in the history.**
  `Record\Persist` wrote the `bdus_versions` snapshot before the `UPDATE`, outside
  any transaction, so a constraint or trigger rejecting the change still added a
  phantom version. Snapshot and `UPDATE` now share one transaction, and the delete
  snapshot moves inside `deleteAll()`'s transaction.

## [5.16.4] - 2026-10-31

### Fixed

- **Profile page: non-administrators could not save their own profile.** The form
  always sent `privilege`, which the API rejects for non-admins
  (`not_enough_privilege`), so name, email and password edits failed. The form now
  omits it for non-admins.

### Security

- **`POST /api/user` now enforces the minimum password length.** Registration and
  password reset already rejected passwords under 8 characters
  (`password_too_short`); the user form endpoint (new users and password changes,
  including a user changing their own) accepted any length. It now applies the same
  constant (`Login::MIN_PASSWORD_LENGTH`) and the same error code.
- **Changing your own password now requires the current one.** A non-administrator
  sending `password` for their own account in `POST /api/user` must also send
  `current_password` (`current_password_required` / `current_password_wrong`), so a
  stolen token alone no longer takes over the account. Administrators and admins
  resetting another user's password are exempt.
- **A password change revokes already-issued tokens.** `token_version` is now bumped
  after any password change through `POST /api/user`; when the user changed their
  own password the response carries a fresh `token`, which the profile form stores
  so the user stays logged in.

## [5.16.3] - 2026-10-31

### Fixed

- **SQLite: SQL views were dropped at the next login.** `Migrate::run()` removed
  every view first (meant for v4 leftovers) and `run()` also runs at login when
  nothing is pending, so a view an administrator had registered as a table
  disappeared. The removal now happens only in the v4 → v5 major upgrade
  (`Migrate::run($db, $log, true)`); login and the minor upgrade leave views alone.
  MySQL and PostgreSQL were not affected (the method returns immediately there).

### Docs

- **New guide page "SQL views as tables"** (`guide/setup/views.md`): how to get
  columns hidden by role, rows per role and a draft → review → validated flow with
  SQL views registered as tables plus triggers on the base table, with a complete
  example, the limits, and a table of what was proven (MariaDB 10.11, PostgreSQL 16) and what was
  not. No new feature: it documents what the application already allows. Related
  pages updated: fit assessment (`evaluate`), groups, DBML, the developer pages on
  the database layer, config/API keys, record lifecycle and permissions, and
  `llms.txt`. Documented limits include: on SQLite views are dropped at the next
  login; a rejected save still writes a `bdus_versions` row; trigger messages do not
  reach the user.

### Fixed

- **Dark mode: the "Upgrade available" and "Upgrade complete" screens were
  unreadable.** The two banners had a pale background that does not change with the
  theme and white text (about 1:1 contrast). They are now a tint of the accent colour
  over the card, with theme-aware text (about 11:1 for the title and 7:1 for the hint,
  in both themes).

## [5.16.2] - 2026-10-30

### Fixed

- **DBML import ignored `bdus:geodata=1` and `bdus:fuzzy_date=1`.** The preview
  listed them, but the tables were created without the plugin: a GeoJSON import
  wrote its geometries to `bdus_geodata` and the record view and the map never
  showed them, and a `fuzzy_date` table had no `chrono_*` columns. The import now
  switches the plugins on exactly as Config → Tables does (`bdus:rs=1` already
  worked): `geodata` sets the table flag; `fuzzy_date` adds the five `chrono_*`
  columns with their hidden field definitions, and does not add them twice when
  the DBML lists them as plain columns (as an export of such a table does). The
  activation code is shared with `POST /api/config/table/{tb}/fuzzy-date`
  (`Config\FuzzyDate`), behaviour unchanged.

## [5.16.1] - 2026-10-29

### Fixed

- **DBML import ignored `ref:` — and export dropped relations.** A column with
  `ref: > table.column` in an imported DBML did not create the relation (the
  *Linked records* panel on both tables, and the FOREIGN KEY) unless it was a
  plugin attachment; only `bdus:id_from_tb` made a select. Now every `ref:` of a
  **new** table creates the relation through the same code as Config → Relations
  (config row, FOREIGN KEY, index), after all tables exist, so the referred table
  can be defined later in the file or already exist; existing tables are never
  modified. Policies via `bdus:on_delete` / `bdus:on_update` on the column note
  (`CASCADE`, `RESTRICT`, `SET NULL`, `NO ACTION`; defaults `RESTRICT` /
  `CASCADE`). A ref that cannot become a relation (unknown table or column, plugin
  table, `<` direction, bad policy) is a preview warning, never an error:
  `ref_target_missing`, `ref_plugin_not_allowed`, `ref_direction_unsupported`,
  `invalid_on_delete`, `invalid_on_update`; if the database refuses the constraint
  the apply result carries `relation_skipped:table.column:code`. The preview lists
  the `relations` it would create. The export writes a `ref:` for every relation
  (plugin attachments stay `bdus:is_plugin`), so export → import into a new app
  keeps them. `POST /api/config/relations` now shares its code with the import
  (`Config\Relations`), behaviour unchanged. `openapi.yaml`: the DBML export is a
  `text/plain` download, and the preview and apply responses are described as they
  are (`preview.*`, `result.*`).

## [5.16.0] - 2026-10-27

### Added

- **Groups & permissions — database groundwork (#78)** — migration `M046` creates
  `bdus_groups`, `bdus_user_groups`, `bdus_group_rules` and `bdus_table_locks`
  and adds `bdus_api_keys.group_id`. The tables are empty and nothing reads
  them yet: access control is unchanged. The evaluation engine `Auth\Access`
  (table/row conditions from tier, group rules and locks) is in place and
  unit-tested but not yet called by any controller. See the design note in
  `bdus-docs/dev/groups-permissions-design.md`.
- **Groups & permissions — read enforcement (#78)** — `Authorization::can()`
  accepts a `table:` argument, and `SQL\QueryFromRequest` applies the row-level
  read condition of the current principal to every list, search, export, chart,
  GeoFace and assemblage query. `Chart::getData` now checks read access (it had
  no check at all). With no groups or rules nothing changes.
- **Groups & permissions — single records and satellites (#78)** — a record
  outside the user's row scope is refused like a forbidden one; links,
  backlinks, manual links and RS relations to hidden records, and lookup labels
  from unreadable tables, are left out of the record view; version history,
  deleted-record list, link candidates, field options, used values, the RS
  matrix, the chrono timeline and the table list only show what the user may
  read. `Authorization::can('enter')` now accepts tier 39 (`ENTER`), as
  documented: it used to refuse it, which made that tier unusable.

- **Groups & permissions — writes to records (#78)** — changing or deleting a
  record (save, erase, plugin rows, attached files, RS relations, manual links)
  now goes through one gate: the tier or a group rule must allow it, the record
  must be inside the user's row scope, and it must not be frozen by a table lock
  (`bdus_table_locks`; admins are never blocked). Plugin rows follow their host
  record, relations and links need both ends to be changeable. Creating a record
  needs the tier or a `create` rule; duplicating one also needs to read the
  source. The same gate covers GeoFace geometries, Zotero links and the three
  imports (data, GeoJSON, photos): an import that touches a frozen or
  out-of-scope record is refused as a whole and writes nothing. Search &
  replace is admin-only and, like every admin action, ignores locks.

- **Groups & permissions — API keys with a group (#78)** — `POST /api/api-keys`
  accepts `group_id` (and privilege `39`, which requires it): the group's rules
  scope the key to tables and rows, so a public key can read, say, only
  published records. Such keys reach the data routes only (records, search,
  export, charts, GeoFace, assemblage, chrono and their writes), and a refusal
  to a key is now an HTTP `403`. `GET /api/api-keys` returns `group_id` and
  `group_name`. Keys without a group behave exactly as before.

- **Groups & permissions — admin API (#78)** — new admin-only endpoints to manage
  groups (`/api/groups`, `/api/group/{id}`), their members
  (`/api/group/{id}/members`, `/api/user/{id}/groups`), their rules
  (`PUT /api/group/{id}/rules`, replace-all, validated before anything is
  saved) and table locks (`/api/locks`, `/api/lock/{id}`). Documented in
  `openapi.yaml`. No interface yet: groups, rules and locks are managed through
  the API until the Users view gets its Groups tab.

- **Groups & permissions — what the interface is told (#78)** — `GET /api/tables`
  returns `can: {create, read, update, delete}` for each table (and lists only
  the tables the user may read), `GET /api/info/app` the same flags over all
  tables, `GET /api/records/{tb}` `can` next to `can_add`, and the record view
  computes `can_edit` / `can_delete` with the same rule the save and erase
  endpoints enforce (group rules, row scope, locks) and adds `locked`, which
  admins also see. `Authorization::can('delete')` is new (same tiers as `edit`).

- **Groups & permissions — interface (#78)** — the Users view gets two tabs for
  admins. **Groups**: the built-in levels (read only), then each group with its
  details, members and a permissions grid (one row per table; Create on/off;
  Read/Update/Delete off, all rows, or the rows a filter selects, edited with the
  query builder or as JSON). **Locks**: the frozen row sets, with how many records
  each freezes right now. The user form assigns groups, the API-key form takes a
  group (required for level *Enter*, which `GET /api/users` and the user form now
  list), and a frozen record shows a *Frozen* badge. English and Italian.
- The users list (`GET /api/users`) returns each user's `groups`.

- **Phase 47 of the API tests: the demo profiles on the demo data.** It runs with
  the demo seed (`--seed`) and logs in as *Editor Demo* (writer), *Revisore Demo*
  (level Enter in the Revisori group, with the lock on verified units), an API
  key in that group, and — created for the phase — a self writer and a pending
  user. For each: what it sees, what it can change, what it is refused, on the
  seeded records. It also covers the two levels no other phase exercised.
- **Phase 46 of the API tests: deny by default.** A person and an API key with no
  access of their own, in a group that reads some rows of one table, are thrown at
  73 entry points on every engine: tables without a rule, rows outside it, every
  write, and the administration, configuration and system routes. A refused key
  gets 403, a refused person the usual 200 with an error code. Their own access
  is checked first, so the refusals cannot come from a principal that is simply
  broken.

### Changed

- **Documentation for groups, permissions and locks** — a user-guide page
  (*Groups, permissions & locks*, with screenshots), the privilege-level table of
  *Users & privileges* corrected and the removed per-table overrides taken out, the
  API guide extended with keys that belong to a group, and the design note turned
  into the developer reference *Groups & permissions*.

### Fixed

- **The demo seed called an endpoint removed with the per-table privileges** and
  stopped half-way; it now builds a reviewers group, a level-*Enter* user and a
  lock instead.
- **The test stack no longer shares the dev stack's Docker network.** `test.sh`
  attached its `app` container to `bradypus-net` (declared external) under the
  same service name as the development backend, so the dev Vite proxy
  (`http://app:80`) could reach the test container while tests ran. The test
  project now creates and removes its own network, `bdus-test-net`.

### Removed

- **Per-user, per-table privilege overrides** — the feature was stored and
  editable (Users view → row expansion) but never enforced: the `UAC\UAC`
  object injected into controllers was never consulted, so no override ever had
  any effect. Removed the dead code: `UAC\UAC` and `UAC\Loader`, the endpoints
  `GET/POST /api/user/{user_id}/privileges` and `DELETE /api/privilege/{id}`, the
  `override_count` field of `GET /api/users`, and the panel in the Users view.
  The numeric privilege constants moved to `Auth\Authorization`. Access control
  is unchanged (global tiers). The `bdus_user_table_privs` table is dropped by
  migration `M046`; it is replaced by groups and permissions (#78).

### Security

- `GET /api/search/{tb}/config`, `/api/record/{tb}/templates`,
  `/api/import/{tb}/fields`, `/api/charts` and `/api/saved-queries` now need read
  access to the table (or to some table, for the two lists). The first one
  checked nothing: any signed-in user could list the fields of any table.

- `Record::getFieldOptions` and `Search::getUsedValues` had no privilege check:
  any authenticated user, whatever the tier, could list values and lookup labels
  of any table. Both now require read access to the table the values come from.

## [5.15.8] - 2026-10-27

### Security

- **Any signed-in user could delete any other user, the super admin included.**
  `DELETE /api/user/{id}` (`User::deleteOne`) checked nothing: the SPA hides the
  button from non-admins, but the API did not refuse the call, whatever the level
  of the caller. `POST /api/user/{id}/revoke` (ending another user's session) was
  open in the same way. Both now require an admin, and an admin cannot act on
  someone more privileged than themselves. API keys were never affected (they
  were refused by the route table). Found by testing every entry point as a
  user with no access of their own. **Update as soon as possible.**

## [5.15.7] - 2026-10-22

### Changed

- **Dependency maintenance** — routine minor/patch bumps, no behaviour change:
  - `bdus-api`: `intervention/image` 4.3.3 → 4.3.5 (`composer.lock` only).
    Full PHPUnit + hurl suite green (SQLite).
  - `bdus-app`: `maplibre-gl` 6.13.0 → 6.15.0, `vue` 3.5.43 → 3.5.44, `pinia`
    4.0.3 → 4.1.0, `cytoscape` 3.34.3 → 3.34.4, `marked` 18.1.0 → 18.1.1,
    `@vitejs/plugin-vue` 6.0.9 → 6.0.10. Unit tests and production build
    clean; GeoFace checked in the dev app (geometries render, popup and
    geometry editing work).

## [5.15.6] - 2026-10-21

### Security

- **PHP 8.4.27 — fixes CVE-2026-109618 / CVE-2026-109619** — the Docker image
  base is now pinned to `php:8.4.27-apache`, which contains the upstream fix for
  both critical PHP core flaws (unauthenticated RCE via the multipart upload
  parser and stale request state). This completes the partial mitigation shipped
  in 5.15.5. Redeploy the image (`bdus update`) to be protected.

## [5.15.5] - 2026-10-21

### Security

- **PHP core CVE-2026-109618 / CVE-2026-109619 (partial mitigation)** — the
  Docker image now sets `session.upload_progress.enabled = 0` (BraDypUS does not
  use it), which reduces CVE-2026-109619. The real fix is PHP 8.4.27; the
  official `php:8.4.27-apache` image was not yet published at release time, so
  the base image will be pinned in a follow-up patch. Rebuild with `--pull`.

## [5.15.4] - 2026-10-17

### Fixed

- **Backlink `filter` grew with the number of linked records** —
  `GET /{app}/api/record/{tb}/{id}` returned
  `backlinks.<tb>.filter = { id: { _in: [every linked id] } }`, unbounded and
  sometimes containing an empty id. When the bridge table is a plugin of the
  referenced table (e.g. `places ← manuscripts` via `m_msplaces.place`) it now
  returns `{ m_msplaces: { place: { _eq: 53 } } }`, which selects exactly the
  `tot` records when passed to `/records/{tb}?filter=`. Keys (`tb_id`,
  `tb_label`, `tot`, `filter`, `data`) and direct `links.<tb>.filter` are
  unchanged.
- **Backlink id-list fallback is now clean and bounded** — when the filter
  cannot be expressed relationally, `{ id: { _in: [...] } }` is deduplicated,
  drops null / empty / non-numeric values and is capped at 200 ids; a capped
  list is flagged with `filter_truncated: true` (the filter then no longer
  matches `tot`).

## [5.15.3] - 2026-10-16

### Fixed

- **Renaming a template always failed with `parameter_missing`** —
  `POST /api/template/{tb}/{name}/rename` read the new name from a body key
  (`new_name`) that no caller, including the template editor itself, ever
  sends; the endpoint now reads `new` from the request body, matching what
  the UI actually posts.

## [5.15.2] - 2026-10-15

### Fixed

- **Application status (`on` / `frozen` / `off`) was not enforced by
  `Authorization::can()`** — it read `cfg/app_data.json`, which no longer exists
  since the config moved into the database, so the status was always treated as
  `on`. The Dispatcher now injects the status from `bdus_cfg_app`: `frozen`
  blocks add/edit/multiple-edit/admin checks, `off` blocks enter/read/preview
  for everyone except super admins (same rule as `UAC`). Apps that were set to
  `frozen` or `off` will start behaving as configured.

## [5.15.1] - 2026-10-15

### Added

- **Template editor: JSON code mode** — a Visual / JSON code switch lets you
  paste and edit the whole template. Server-side validation errors are shown
  above the editor instead of only in the console.
- **Plugin fields in core sections** — core sections can include plugin tables
  (`{ "plugin": "tb", "field": "*" | "name", "width": ... }`), rendered as a
  multi-row table in place. The field picker groups core and plugin fields and
  prefixes plugin fields with the plugin name; plugin sections carry a badge.

### Fixed

- **Plugin section with empty `content` showed no columns** — an empty list now
  means "all plugin fields".
- **Templates sidebar** — the template list and the add button sit under the
  selected table.

## [5.15.0] - 2026-10-15

### Added

- **`GET /{app}/api/search/{tb}/values`: optional `q` and `limit`** — server-side
  case-insensitive substring filter (`%`/`_` literal, numeric columns matched as
  text) and result cap (default 50 when either is sent, max 500), with values
  starting with `q` ranked first. Without them the response is unchanged. Field
  and table identifiers are now validated (`parameter_invalid`). OpenAPI
  documents the parameter as `fld` (it previously said `field`).

## [5.14.1] - 2026-10-15

### Fixed

- **Export and backup download returned `unauthenticated`** — the Export button
  and the backup download opened the endpoint in a new tab with `window.open`,
  which cannot send the `Authorization: Bearer` header (the JWT lives in
  `sessionStorage`). Both now go through the new `api.download()` helper, which
  fetches with the token and saves the response as a blob.

### Changed

- **Dependency maintenance** — routine minor/patch bumps, no behaviour change:
  - `bdus-api`: `firebase/php-jwt` 7.1.0 → 7.2.1, `intervention/image` 4.3.2 →
    4.3.3, `monolog/monolog` 3.10.0 → 3.12.1 (`composer.lock` only; the existing
    constraints already allowed them). Full PHPUnit + hurl suite green.
  - `bdus-app`: `maplibre-gl` 6.6.0 → 6.13.0, `vue` 3.5.42 → 3.5.43,
    `vue-router` 5.3.1 → 5.4.0, `vite` 8.2.2 → 8.3.4, `@vitejs/plugin-vue`
    6.0.8 → 6.0.9, `cytoscape` 3.34.2 → 3.34.3, `marked` 18.0.11 → 18.1.0.
    Production build clean; GeoFace checked in the built app (geometries render,
    popup and geometry editing work). From `maplibre-gl` 6.13 the worker is
    self-contained and `maplibre-gl-shared.mjs` is an empty, deprecated file
    (removed in the next major): the copy step in `bdus-app/vite.config.js`
    still works, and can drop it when `maplibre-gl` 7 is adopted.
  - `bdus-docs`: `vue` / `@vue/server-renderer` 3.5.35 → 3.5.43 (docs build
    clean).
  - `source-map-js` 1.2.1 → 1.2.2 in `bdus-app` and `bdus-docs` (transitive,
    build-time only; fixes a DoS on malicious indexed source maps).
  - CI actions: `actions/upload-artifact` v4 → v7, `actions/download-artifact`
    v4 → v8 in `release.yml` (digest hand-off between the image build and
    merge jobs; first exercised by the next release).

## [5.14.0] - 2026-10-02

### Added

- **One place to query the record list.** The text box, the advanced search and
  the SQL search are now a single bar: type in the box and the results follow;
  the **Filters** button opens a panel with two tabs, *Builder* and *SQL*. They
  are alternatives: opening the filters empties and disables the text box, and
  it stays disabled while a filter is applied (a badge on Filters counts the
  conditions). What is applied shows as removable chips under the bar — a group
  is one chip, with its parentheses — and *Remove filters* clears them. *Apply*
  closes the panel. Sorting and the visible columns are untouched, saved
  searches stay with the other actions (the pin icon, or the "⋯" menu on small
  screens), and old links (`qt=fast`, `qt=expert`, `qt=advanced`) still open.
  - `bdus-app/src/views/DataView.vue`
- **Advanced search: nested AND / OR groups.** The query builder is now a tree:
  each group says whether *all* or *at least one* of its conditions must match,
  and a group can contain sub-groups, so `Site = Colle Oppio AND (Type = Fill OR
  Type = Layer)` can be built — something the flat list of per-row connectors
  could not express (the v4 parentheses). The arrows on each row group it with
  the row above (⇥) or take it out of its group (⇤); a group left with one row
  dissolves by itself, up to three levels deep. Under the tree an *Equivalent
  to* line shows the query with its parentheses. Existing bookmarks and links
  with the previous format keep working and open as the same query. No change
  to the API.
  - `bdus-app/src/utils/filterTree.js`, `bdus-app/src/components/query/`,
    `bdus-app/src/views/DataView.vue`, `bdus-app/tests/filterTree.test.mjs`

### Changed

- **Record list code split up, no change in behaviour.** `DataView.vue` went from
  about 1400 lines to about 270: the search lives in `useRecordQuery` and the
  `QueryBar` component, the fetch in `useRecordList`, the visible columns in
  `useColumnPrefs`, the result actions (export, map, chart, timeline, matrix) in
  `useResultActions` and `ResultActions`. The request body is built in one
  place (`utils/recordQuery.js`, with tests) instead of four near-copies, and
  the visible columns are always sent as a list.
  - `bdus-app/src/composables/`, `bdus-app/src/components/query/`,
    `bdus-app/src/utils/recordQuery.js`, `bdus-app/tests/recordQuery.test.mjs`
- **Record list: search as you type.** The fast-search box now runs the search
  while you type (after a 300 ms pause, from 2 characters), like the search in
  most tools; Enter runs it at once and clearing the box clears the search. The
  blue search button is gone (a magnifier now sits inside the box). A newer
  search cancels the one still running, so a slow older response can never
  overwrite the newer results.
  - `bdus-app/src/views/DataView.vue`, `bdus-app/src/api/index.js`

### Fixed

- **Export with an unknown `format` no longer falls back to CSV.** `format=pdf`
  (or any value other than `csv`, `json`, `xlsx`) now answers
  `invalid_parameters` instead of silently handing back a file in a format that
  was not asked for.
  - `bdus-api/controllers/Record.php`, `bdus-api/lib/DB/Export/Export.php`
- **The SQL search is restricted to administrators (#76).** Its only guard was
  a keyword stripper that mangled legitimate values (`LIKE '%file%'` matched
  everything), could be bypassed with nested keywords, and let any reader
  `SELECT` from any table. Raw SQL now requires the `admin` privilege, enforced
  in the one place every search goes through (list, export, charts, GeoFace,
  stratigraphic series); the **SQL** tab is hidden from everyone else.
  - `bdus-api/lib/SQL/QueryFromRequest.php`,
    `bdus-app/src/composables/useRecordQuery.js`, `bdus-app/src/stores/auth.js`
- **The record list did not fill the page.** The table grew only to its own
  content: a screen of empty space under five visible rows, and the pagination
  floating halfway up the page. The list now takes the full height (the same
  fix the record view already had) and its table scrolls inside it. Making that
  visible exposed two flaws in how the table's height is worked out, also fixed:
  it ignored the pagination's margins (so the page numbers were cut off at the
  bottom), and it never followed its container — opening the filter panel or
  adding chips left the table overflowing the page.
  - `bdus-app/src/views/DataView.vue`, `bdus-app/src/composables/useFlexTableHeight.js`
- **Exporting a list narrowed with the advanced search exported the whole
  table.** The export understood the text search, SQL and ready-made filters but
  not the query builder's own URL state (`qt=advanced`), so a list showing 48
  records downloaded all 103. It now applies the builder's filter — including
  nested groups and links saved in the older `rows` format. Found while
  reworking the search bar.
- **The export no longer falls back to "everything" on a parameter it cannot
  read.** A malformed `filter` or `q`, an unknown `qt`, `qt` without `q` (or
  `q` without `qt`), or a `qt=advanced` payload without a `filter` now answers
  `{"status": "error", "code": "invalid_parameters", "detail": "…"}` naming the
  parameter, instead of quietly exporting the whole table. Empty values count as
  absent. The reading of these parameters moved into `SQL\ExportSearch`, with
  20 unit tests.
  - `bdus-api/lib/SQL/ExportSearch.php`, `bdus-api/controllers/Record.php`,
    `bdus-api/openapi.yaml`, `bdus-api/tests/Unit/ExportSearchTest.php`,
    `bdus-api/tests/api/04d_export.hurl`
- **The SQL tab's help text named a button that no longer exists** ("Unlike
  Advanced search…"); it now says the Builder, and tells you that the words
  `update`, `delete`, `insert`, `create`, `drop`, `alter`, `truncate`,
  `execute`, `file` and `index`, and `;`, are removed from the query wherever
  they appear — quoted text included.
  - `bdus-app/src/locale/{en,it}.json`
- **Two labels in the record view showed their raw translation key** (the
  layout picker's default entry, `default_layout`, and the template picker's
  tooltip, `template`), in English and Italian.
  - `bdus-app/src/locale/{en,it}.json`
- **Record list toolbar on small screens.** Below 640 px the row of 11 buttons
  squeezed the search box to almost nothing. The secondary actions (advanced and
  SQL search, saved searches, columns, export, chart, map, timeline, Harris
  matrix) now sit behind one "⋯" menu, "New record" is left to the floating +
  button, and the active-search tag wraps to its own line. Wider screens are
  unchanged.
  - `bdus-app/src/views/DataView.vue`, `bdus-app/src/composables/useMediaQuery.js`
- **"Visible columns" showed its raw translation key** (`preview_fields`) in the
  record list's column picker, in English and Italian.
  - `bdus-app/src/locale/{en,it}.json`
- **The file preview no longer runs off the bottom of the screen.** The preview
  window sat 100px from the top with the image capped at `82vh` plus header and
  footer around it, so any tall image pushed the bottom (and the new
  Previous/Next buttons) 70–95px below the viewport, with empty space above.
  The preview now opens almost full screen and the image fits whatever is left
  after the header and footer — shrinking to fit, never enlarged, so a small
  image keeps its natural size, centred. PDFs and other documents fill the same
  area.
  - `bdus-app/src/views/FilesView.vue`

## [5.13.0] - 2026-10-02

### Added

- **`ids_only=1` on the record and file lists.** `GET /api/records/{tb}` and
  `GET /api/files` can return the ordered ids of the *whole* result set
  (records: `{ total, ids, truncated }`; files: `{ total, files: [{id, ext,
  filename, is_image}], truncated }`) instead of one page. Same filter, columns
  and sort as the paginated list, capped at 5000. It is the backend for the
  upcoming Previous/Next navigation in the record view and the file preview
  (#67). `openapi.yaml` documents the parameter and the response.
  - `bdus-api/controllers/Record.php`, `bdus-api/controllers/File.php`,
    `bdus-api/openapi.yaml`, `bdus-api/tests/Integration/IdsOnlyTest.php`,
    `bdus-api/tests/api/44_ids_only.hurl`

- **Previous / Next in the record view.** A record opened from a list now
  shows "← 61 of 103 →": step through the list's records in the order the list
  shows them (its sort, search and filter), without going back to the list each
  time. Works across pages of the list. `←` / `→` do the same when no field has
  focus; the bar is hidden while editing. It only appears when you arrive from
  a list (not from a link, a map popup or a bookmark), and survives a page
  refresh. Navigation replaces the history entry, so the browser's Back button
  and the "back to list" link still return to the list (#67).
  - `bdus-app/src/stores/listNavigation.js` (new),
    `bdus-app/src/views/DataView.vue`, `bdus-app/src/views/RecordView.vue`,
    `bdus-app/src/locale/{en,it}.json`

- **Previous / Next in the file preview.** The preview of a file in File
  management now has "‹ 3 / 7 ›" buttons and `←` / `→` keys that step through
  *every* file the list matches (its search and "orphans only" filter), not just
  the page on screen. `Esc` closes the preview even right after reaching the
  first or last file (#67).
  - `bdus-app/src/views/FilesView.vue`, `bdus-app/src/locale/{en,it}.json`

### Fixed

- **Record lists sorted on a non-unique column now have a stable order.**
  `QueryFromRequest::setOrder()` emitted `ORDER BY <field>` with no tie-breaker,
  so rows sharing the sort value (a status, a type, a site…) came back in an
  engine-defined order that could differ between two `LIMIT`/`OFFSET` requests:
  a record could show on two pages, or on none. It now appends the primary key
  in the same direction (`ORDER BY items.status desc, items.id desc`), so `desc`
  is the exact reverse of `asc`. A hand-written `ORDER BY` inside an expert SQL
  query is left untouched.
  - `bdus-api/lib/SQL/QueryFromRequest.php`

## [5.12.3] - 2026-09-28

### Added

- **A test that fails when `openapi.yaml` and the router disagree.**
  `OpenApiParityTest` compares the method + path of every `Router::addRoute()`
  with the operations under `paths:` in `bdus-api/openapi.yaml`, in both
  directions, and lists the offenders. The spec had drifted silently twice in a
  week (#68). It reads both files as text (the route table sits inside
  `Router::dispatch()`; no YAML parser is a dependency) and has a sanity test so
  it cannot pass vacuously. It checks which operations exist, not their
  request/response schemas. Runs with `phpunit` / `bdus-api/test.sh`.
  - `bdus-api/tests/Unit/OpenApiParityTest.php`

### Changed

- **OpenAPI spec brought back in sync with the router.** It now documents the
  six operations added since the last reconciliation — the four Pleiades
  routes (search, place lookup, table activate/deactivate),
  `PUT /api/geoface/color-field` and `POST /api/chart/{id}` — plus
  `COUNT_DISTINCT` and the `style` options of a chart definition, the two
  payload shapes of a chart's `filter`, the error codes of
  `POST /api/chart/data`, and the `_nstarts_with` / `_nends_with` filter
  operators. Router and spec: 182 = 182. Its two operator tables, which
  contradicted each other on `_contains`, now agree.
  - `bdus-api/openapi.yaml`

- **User guides brought up to date with 5.12.2** (#70). *Geodata & GeoFace*:
  the WKT editor in the record view (edit / delete / add), the popup's "Open
  record" link, drag/reshape of existing geometries on the map and who may do
  it; the switch that enables geodata is in Config → Tables, not Config →
  Fields. *Charts*: the Run button, the globe/lock share icons, the dedicated
  chart URLs, "Show filter (JSON)" and "View matching records". *Files*: the
  preview window. Three screenshots are new and two re-shot.
  - `bdus-docs/guide/system-plugins/geodata.md`, `bdus-docs/guide/usage/charts.md`,
    `bdus-docs/guide/usage/files.md`, `bdus-docs/dev/sql-layer.md`

### Fixed

- **PostgreSQL: deleting a record from a table with stratigraphic relations
  (RS) always failed; on SQLite and MySQL it left the record's RS rows
  behind.** `Record\Persist::deleteAll()` removed a record's `bdus_rs` rows by
  the value of the table's configured `rs` field (e.g. a sigla such as
  `US003`), but `bdus_rs.first` / `second` are `INTEGER` record ids (see
  `Record\Read::getRs()` and the RS endpoints). PostgreSQL refuses to compare
  an integer column with `'US003'`, so the whole delete was rolled back and the
  API answered `no_record_deleted`; SQLite and MySQL simply never matched, so the
  relations of a deleted record were left dangling (the Harris Matrix later had
  to tolerate them, 5.9.5) — or, for a numeric `rs` field, matched another
  record's id. It now deletes the rows where the record's id is `first` or
  `second`. Relations orphaned by earlier deletions are not cleaned up.
  - `bdus-api/lib/Record/Persist.php`, `bdus-api/tests/Integration/RecordPersistTest.php`

- **MySQL / MariaDB: three pieces of SQL that the engine rejects.** Found by
  running the API suite against a real MariaDB for the first time.
  - Saving a relation (or a table with links) failed: the legacy-index cleanup
    sent `DROP INDEX IF EXISTS name`, valid on SQLite/PostgreSQL only. It now
    looks the index up and drops it with `DROP INDEX name ON table` on MySQL.
    (`bdus-api/lib/Config/ToDB.php`, `bdus-api/controllers/Config.php`)
  - "Check plugin data before delete" and "erase plugin data" quoted the
    plugin table with `"…"`, which MySQL reads as a string, not an identifier.
    (`bdus-api/controllers/Record.php`)
  - The chronological timeline / density queries used `ORDER BY … NULLS
    LAST`, which MySQL lacks; they now sort on `(chrono_from IS NULL)` first,
    same order on every engine. (`bdus-api/controllers/Chrono.php`)

- **Test suite: `test.sh --db=pgsql|mysql` and `--all-engines` ran on SQLite.**
  `vars.env` (`DB_ENGINE=sqlite`) was loaded after the flag was parsed and
  overrode it, so only the containers changed while the app under test was
  always SQLite. An explicit `--db` now wins. With the suite genuinely on
  PostgreSQL and MariaDB it passes on all three engines after the fixes above.
  - `bdus-api/test.sh`, `bdus-api/tests/api/vars.env`

- **PostgreSQL: text searches were case-sensitive, unlike SQLite and MySQL.**
  A search for `imp` found `imp002` but not `IMP001` on PostgreSQL, while both
  were found on the other engines. Every text search compiled to a plain
  `LIKE`, which is case-insensitive on SQLite (ASCII) and MySQL (per
  collation) but case-sensitive on PostgreSQL — so the advanced-search
  operators (`_contains`, `_icontains`, `_ncontains`, `_starts_with`,
  `_ends_with`, `_nstarts_with`, `_nends_with`; the "Contains" default among
  them), the fast search in the main bar, the record-link autocomplete and the
  file search by name/description/keywords all behaved differently there.
  They now use `ILIKE` / `NOT ILIKE` on PostgreSQL through a new
  `SQL\Like::operator()`; the SQL sent to SQLite and MySQL is unchanged.
  `JsonFilter` takes the engine as an optional third constructor argument
  (default: plain `LIKE`). `_contains` is now case-insensitive on PostgreSQL
  too, as it already was elsewhere. The OpenAPI notes and the SQL-layer dev
  page, which described the operators as engine-dependent or `_contains` as
  case-sensitive, are updated.
  - `bdus-api/lib/SQL/Like.php` (new), `bdus-api/lib/SQL/Filter/JsonFilter.php`,
    `bdus-api/lib/SQL/QueryFromRequest.php`, `bdus-api/controllers/Record.php`,
    `bdus-api/controllers/File.php`
  - tests: `LikeTest`, `JsonFilterTest`, `QueryFromRequestTest`, hurl phases
    18, 19 and 34 (lower-case needle against upper-case data, on every engine)

- **Config → DBML: "Download .dbml" failed with `app_prefix_required`.** The
  export button built its URL by hand as a bare `/api/config/dbml` and called
  `fetch()` directly, bypassing the `api.*` helpers that prefix every request
  with the current app since the app-scoped API of 5.9.0 — so the server
  rejected it (the sibling Preview and Apply calls go through `api.post` and
  were unaffected). It now builds the URL with `apiUrl()`, the same helper
  the data export and backup download use.
  - `bdus-app/src/components/config/DbmlPanel.vue`

- **Custom field widgets never loaded — the field silently showed its plain
  value instead.** `DynamicWidget.vue` fetched the widget module from a bare
  `/api/widget/{name}`, which the app-scoped API of 5.9.0 rejects, and its
  catch-all fallback (render the raw value as text) hid the failure, so no
  error ever surfaced. Same root cause as the DBML export fix above; it now
  builds the URL with `apiUrl()`.
  - `bdus-app/src/components/record/DynamicWidget.vue`

- **Chart wizard: "View matching records" showed 0 records for a chart
  created from a search** (introduced with the filter-inspection link in
  5.12.2). The wizard holds the search payload DataView handed over — a
  `{ filter, sort_field, sort_dir }` wrapper for an advanced search, or
  `{ search_type: 'sqlExpert', querytext, … }` for an SQL-expert one — and
  passed it unchanged as DataView's `?filter=`, which expects the bare filter
  object, so DataView filtered on a field literally named "filter". The link
  now unwraps the advanced-search filter and opens an SQL-expert search
  through `?qt=expert&q=`; a bare filter (charts saved before the wrapper
  existed) still passes through untouched. The chart itself was never
  affected — only the preview link.
  - `bdus-app/src/views/ChartsView.vue`

## [5.12.2] - 2026-09-22

### Fixed

- **File management: renaming a file could show the extension twice** —
  baked into the stored `filename` (e.g. carried over from data older than
  this UI) inside the editable name field, and once more in the grey `.ext`
  suffix rendered right next to it. `FilesView.vue` now strips a trailing
  `.{ext}` from `filename` defensively wherever it's read (list load, save,
  replace-file), so already-affected records self-heal on next load instead
  of needing a manual data fix. While in there: blur/Enter on the
  filename/description/keywords fields fired a `PATCH /api/file/{id}` even
  when nothing had actually changed; each file now keeps a snapshot of its
  last-saved values and the save is skipped when nothing differs from it.
  - `bdus-app/src/views/FilesView.vue`

- **File management: the preview modal left a narrower-than-usual image
  pinned to the left, with a lot of empty space to its right.** The modal
  body now centers its content, so the image sits in the middle regardless
  of how much wider the modal is than the image itself.
  - `bdus-app/src/views/FilesView.vue`

- **Chart wizard: the inherited filter hint gave no way to see or verify
  what was actually being filtered.** Creating or editing a chart from a
  filtered search showed only a static "Uses the filter from the search you
  created it from" line, with the filter itself invisible — unsafe to leave
  opaque next to a stored chart title that describes it. Added a "Show
  filter (JSON)" toggle plus a "View matching records" link that opens
  DataView with the exact same filter applied, so the data behind the chart
  can be checked directly instead of taken on faith.
  - `bdus-app/src/views/ChartsView.vue`, `bdus-app/src/locale/en.json`,
    `bdus-app/src/locale/it.json`

- **Charts list: no way to run a chart except clicking its title, and the
  share/unshare toggle used a star icon that reads as "add to favourites"
  rather than "share."** Added a dedicated Run button to each card's action
  row (the title click still works too), and swapped the star for the
  globe/lock pair already used for the same share/unshare toggle in
  Assemblage Analysis, for a clearer and more consistent affordance.
  - `bdus-app/src/views/ChartsView.vue`

- **Charts: viewing or editing a chart never changed the URL** — everything
  happened behind `/{app}/charts` as local component state, so the browser
  back/forward buttons did nothing useful, a reload always landed back on
  the list, and a chart couldn't be bookmarked or linked to directly. Chart
  view and edit now have their own URLs (`/{app}/charts/:id`,
  `/{app}/charts/:id/edit`, `/{app}/charts/new`), with `ChartsView.vue`
  deriving its state from the route (and a route watcher) instead of from
  button click handlers directly mutating local refs.
  - `bdus-app/src/router/index.js`, `bdus-app/src/views/ChartsView.vue`,
    `bdus-app/src/views/DataView.vue`

- **GeoFace map popups showed a record's preview fields but no way to open
  the record itself**, breaking the loop back from map to data — the popup
  correctly summarized the record but the trip back into it required
  finding it again by hand in the data table. Popups now include an "Open
  record" link to the record's read view, navigated via the SPA router
  (no full page reload).
  - `bdus-app/src/views/GeofaceView.vue`

- **A record's geographic data was read-only from the record view** — a
  "1 geometry" count and nothing else, even in edit mode. Restoring what a
  pre-v5 version had: each geometry now shows its WKT coordinates in an
  editable field (useful for pasting coordinates from GPS/Google Maps/etc.),
  with a delete button and an "add geometry" panel for a record with none
  yet. `Geoface::saveNew()`/`updateGeometry()` now accept a raw WKT string
  in addition to GeoJSON, so the record-view editor doesn't need its own
  WKT→GeoJSON parser — it sends the text as typed and the backend validates
  it via the existing `WktGeoJson::toGeoJson()`.
  - `bdus-app/src/components/record/GeodataSection.vue` (new),
    `bdus-app/src/views/RecordView.vue`,
    `bdus-api/controllers/Geoface.php`,
    `bdus-api/tests/Integration/GeofaceCtrlTest.php`,
    `bdus-app/src/locale/en.json`, `bdus-app/src/locale/it.json`

- **GeoFace's map lost the ability to move an existing marker or reshape a
  line/polygon's vertices** — the drawing tools could only create new
  geometries; an already-placed one could only be viewed. A marker's popup
  now has an "Edit geometry" link that hands it to the draw control (a
  point becomes draggable as a whole, a line/polygon's vertices become
  individually draggable), reusing the existing update/delete persistence
  the draw-new flow already had. Two real bugs surfaced building this: a
  stale MapLibre event-object reference (`e.features[0]` read after the
  library had already reused the object), and mixing legacy `$type` filter
  syntax with an expression-style `get()` condition in the same `all`,
  which silently zeroes out the whole layer instead of erroring. The "Edit
  geometry" link and draw controls follow the same `canUserEdit`
  (`Authorization::can('edit')`) gating as the rest of GeoFace, both in the
  UI and independently re-checked server-side on every write endpoint.
  - `bdus-app/src/views/GeofaceView.vue`, `bdus-app/src/locale/en.json`,
    `bdus-app/src/locale/it.json`

## [5.12.1] - 2026-09-16

### Fixed

- **Record list: FK fields now show the referenced record's label, not its
  raw id.** The results table in `DataView.vue` used to display the raw
  numeric id for any lookup field (`id_from_tb`), while the single-record
  view and the guided search already resolved it to the target table's
  `id_field`. `SQL\QueryFromRequest` gains an opt-in `$resolve_fk_labels`
  constructor flag (used only by `Record::getRecords()`, so exports/charts/
  geoface/assemblage-analysis are unaffected) that `LEFT JOIN`s each selected
  lookup field's referenced table — same convention as
  `Record\Read::getTbRecord()` — and sorts on the resolved label instead of
  the raw id when that column's header is clicked. `DataView.vue` prefers the
  resolved value, falling back to the raw id for an unresolved/broken FK.

## [5.12.0] - 2026-09-16

### Changed

- **Chart management moved to a dedicated full-page view.** Charts used to be
  reachable only via an icon in the record-list toolbar, opening a modal that
  mixed the builder with a list of charts from *every* table, not just the one
  the icon was clicked from. Replaced with a new "Charts" entry in the main
  menu (`/:app/charts`, `bdus-app/src/views/ChartsView.vue`): a full-page list
  of all charts (click the title to run one full-width), a "New chart" wizard,
  and per-chart edit/share/delete actions. No modals involved.
  - Building a *filtered* chart is now guided rather than free-text SQL: a new
    "Create chart from this view" action in `DataView.vue`'s toolbar hands off
    the table and the currently active advanced/expert search filter — via
    the same shape `Chart.php::getData()` already accepts — into the wizard,
    which starts pre-filled and locked to that table. The plain "New chart"
    entry from the menu still works standalone, just without a filter (all
    rows) — building one from scratch requires DataView's existing, familiar
    filter UI rather than reinventing a second one inside the wizard.
  - New `bdus-app/src/components/ChartBuilder.vue` (the type/fields/style
    builder, extracted from the removed `ChartPanel.vue`) and
    `ChartResult.vue` (chart.js rendering, shared by the wizard preview and
    the full-page run view).
  - Backend gains `Chart::updateChart()` (`POST /api/chart/{id}`) — charts
    could previously only be created or deleted, never edited in place.
  - `bdus-app/src/router/index.js`, `commands/navItems.js`, `utils/icons.js`
    (new `chart-bar` icon), `locale/{it,en}.json`.
  - Tests: `tests/Integration/ChartCtrlTest.php`, `tests/api/07_charts.hurl`.

## [5.11.0] - 2026-09-15

### Added

- **New system plugin: Pleiades gazetteer place-name linking.** Links a record to a
  toponym in the [Pleiades](https://pleiades.stoa.org) ancient-places gazetteer —
  search-as-you-type against a server-proxied Pleiades API, select a place to fill
  `pleiades_id`/`pleiades_label` plus a free-text `pleiades_alt_label`, and drop its
  representative point into GeoFace. Removing the link, or deleting the record,
  cleans up both the fields and the geometry. One toponym per record: plain
  `pleiades_*` columns on the host table, activated per table exactly like
  fuzzy-date/osteology, not a satellite plugin table. Geometry reuses the existing
  GeoFace endpoints as-is — a `pleiades_geo_id` bookkeeping column tracks the
  plugin's own geometry so cleanup never touches an unrelated, manually-drawn one on
  the same record.
  - `bdus-api/lib/Pleiades/Client.php`, `PleiadesException.php`,
    `bdus-api/controllers/Pleiades.php`, `Config.php` (`activatePleiades`/
    `deactivatePleiades`), `Record.php` (`has_pleiades` flag, `erase()` cleanup
    hook), `lib/Bdus/Router.php`
  - `bdus-app/src/components/record/PleiadesSection.vue`, `RecordView.vue`,
    `components/config/ConfigTableForm.vue`, `locale/{it,en}.json`
  - Tests: `tests/Unit/PleiadesClientTest.php`, `tests/Integration/PleiadesCtrlTest.php`,
    `tests/api/43_pleiades.hurl`
  - Docs: `bdus-docs/guide/system-plugins/pleiades.md`

### Fixed

- **Clearing a field to `null` on an existing record's UPDATE never actually cleared
  it, for any table** — silently dropped instead, leaving the old value in place.
  `Persist.php` used `isset($data['_val'])` to collect changed fields;
  PHP's `isset()` treats an explicitly-null value as "not set". INSERT was
  unaffected in practice (an omitted nullable column just defaults to `NULL`),
  which is why this went unnoticed until the Pleiades plugin's "remove the link"
  flow (an UPDATE that nulls four fields) exposed it. Fixed in three spots (core
  fields, plugin-row update, plugin-row insert) by switching to
  `array_key_exists('_val', $data)`.
  - `bdus-api/lib/Record/Persist.php`, `tests/Integration/RecordPersistTest.php`

## [5.10.2] - 2026-09-14

### Fixed

- **`POST /api/record/{tb}` (insert), duplicate and bulk CSV import all failed
  with a generic "Database error" when authenticated via an API key, on any
  table** (#56). API-key auth has no human identity by design
  (`Auth\CurrentUser::id()` returns `0` for it), but `creator` is a nullable
  FK to `bdus_users(id)` (`ON DELETE SET NULL`) — `0` is never a valid user
  id, so writing it violated the FK constraint on every engine, regardless
  of any other field in the payload. The three call sites that defaulted a
  falsy `CurrentUser::id()` to `0` now default to `null` instead, which is
  the column's actual "no human creator" value.
  - `bdus-api/controllers/Record.php` (`saveRecord()` INSERT,
    `duplicateRecord()`), `bdus-api/controllers/Import.php` (`importData()`)
  - `bdus-api/tests/Integration/RecordCtrlSaveEraseTest.php`,
    `RecordCtrlDuplicateTest.php`, `ImportCtrlTest.php`,
    `bdus-api/tests/api/25_api_keys.hurl` (end-to-end: create an API key,
    use its raw value as a Bearer token to insert a real record)

## [5.10.1] - 2026-09-13

### Fixed

- **Every INSERT into a generic plugin table (`is_plugin=1`, e.g. `misure`,
  `m_reperti_in_us`) failed silently with a "Database error" (HTTP 200,
  `status: error`), and self_writer ownership on such tables was silently
  broken across the entire CRUD surface — read, update, delete, duplicate.**
  Plugin tables have no `creator` column by design — ownership is inherited
  from the host record via `id_link` — but `saveRecord()` (INSERT),
  `duplicateRecord()`, `getRecord()`'s `can_edit`/`can_delete` metadata, and
  the self_writer ownership checks in `saveRecord()` (UPDATE) and `erase()`
  (DELETE) all assumed every table has its own `creator`. Every plugin-table
  INSERT/duplicate hit a real DB-level "no such column" exception, hidden
  behind the generic error envelope; every self_writer ownership check (and
  the UI's own can_edit/can_delete hints) read `creator` directly off the
  plugin row (always null there) instead of resolving it through the host
  record, so a self_writer could never edit or delete a plugin row of a
  record they actually owned, and wouldn't even see the option in the UI.
  `saveRecord()` and `duplicateRecord()` now skip writing `creator` on
  plugin tables entirely, and a shared `resolveOwnerCreator()` helper
  resolves self_writer ownership via `plugin_of` → `id_link` → the host
  record's own `creator`, used by `saveRecord()` (UPDATE), `erase()` and
  `getRecord()`.
  - `bdus-api/controllers/Record.php`,
    `bdus-api/tests/Integration/RecordCtrlSaveEraseTest.php`,
    `bdus-api/tests/Integration/RecordCtrlDuplicateTest.php`,
    `bdus-api/tests/Integration/RecordCtrlGetRecordTest.php`,
    `bdus-api/tests/api/19_seed_demo.hurl`

- **Config → Relations: the on_delete/on_update policy dropdowns (RESTRICT,
  CASCADE, SET NULL, NO ACTION) gave no indication of what they actually do**,
  so it was easy to pick one without realizing its real-world consequence. A
  short explanation now appears under each dropdown, naming the two actual
  tables involved — e.g. "Deleting a record in Siti Archeologici will
  automatically and permanently delete every related record in Saggi di
  scavo." — so whoever configures a relation can see what will happen before
  saving.
  - `bdus-app/src/components/config/ConfigRelations.vue`,
    `bdus-app/src/locale/en.json`, `bdus-app/src/locale/it.json`

- **`md`/`long_text` fields opened as a single-line box that only grew once
  you started typing.** `autoSize` was passed to ant-design-vue's
  `Input.TextArea` as a bare boolean instead of `{ minRows, maxRows }` —
  with no explicit row counts, the component collapses to the content's own
  scroll height on mount, silently ignoring the `rows` attribute next to it.
  Both field types now start at a sensible multi-line height (`minRows: 5`
  for `md`, `3` for `long_text`) and still grow further as content is
  typed. `md` fields also gained a minimal formatting toolbar (bold,
  italic, link, bulleted/numbered list, inline code) that wraps the
  current selection or prefixes the current line(s) and restores
  focus/selection afterwards, next to the existing edit/preview toggle.
  - `bdus-app/src/components/record/FieldEditor.vue`,
    `bdus-app/src/locale/en.json`, `bdus-app/src/locale/it.json`

- **Some toasts showed literal `{count}`/`{applied}`/`{skipped}` text instead
  of real numbers** — e.g. Config → Relations → "Apply all" read "Constraints
  applied: {applied} applied, {skipped} skipped (orphans or errors)". The
  `t()` i18n helper only ever substituted positional `%s` placeholders, but
  a handful of call sites (and their locale strings) had been written
  against `{name}`-style placeholders instead, which were silently never
  replaced. `t()` now also accepts a single plain-object argument for
  `{name}` substitution — needed by the DBML import preview, which renders
  a generic list of heterogeneous `{code, ...fields}` error/warning objects
  where each code has different dynamic fields — while the other affected
  call sites were converted to the existing `%s` convention used
  everywhere else.
  - `bdus-app/src/i18n/index.js`, `bdus-app/src/components/config/ConfigRelations.vue`,
    `bdus-app/src/components/config/DbmlPanel.vue`,
    `bdus-app/src/locale/en.json`, `bdus-app/src/locale/it.json`

## [5.10.0] - 2026-09-13

### Changed

- **Info screen: collapsed the api/app version badges into one.** Since the
  monorepo consolidation, `bump-version.sh` always sets `bdus-api` and
  `bdus-app` to the same version number in one commit/tag — showing them as
  two separate badges was leftover from the polyrepo era, when they really
  could drift apart. The "project version" badge (the version this specific
  app/database was last upgraded to, which can genuinely lag behind until a
  pending migration is applied) is unchanged.
  - `bdus-app/src/views/InfoView.vue`

### Added

- **Config → Tables: Preview fields are now reorderable by drag** (#60). The
  multi-select still adds/removes fields; a new row of chips below it (drag
  handle, same pattern as the record file gallery) lets you drag them into
  the order they should appear in the record list, instead of having to
  clear the whole selection and re-pick every field in the right order.
  - `bdus-app/src/components/config/ConfigTableForm.vue`
  - Docs: `bdus-docs/guide/setup/preview-config.md`,
    `bdus-docs/guide/setup/create-table-sites.md` (both described a
    comma-separated text field that hasn't existed for a while — corrected
    while in there), re-shot `table-settings.png`

- **Image settings extended beyond max size**: App settings now optionally
  convert uploaded raster images to a standard web format (WebP or JPG) at a
  configurable quality (1-100, default 85) and DPI (default 72), alongside
  the existing max-size resize. Off by default. Animated GIFs are never
  converted (would collapse the animation) but are still resized if
  oversized. Applies to both new uploads and file replacement; the physical
  file and `bdus_files.ext` stay in sync when conversion changes the
  extension. Note: with the GD driver (the only one available), EXIF/GPS
  metadata is not preserved across a resize or conversion — this already
  applied to the existing max-size resize and is not a regression.
  - `bdus-api/lib/Image/Resizer.php` (`process()`), `bdus-api/lib/Config/AppSettings.php`,
    `bdus-api/lib/Config/Config.php`, `bdus-api/lib/DB/System/Migrations/M045_AddImageConversionSettings.php`,
    `bdus-api/controllers/Record.php`, `bdus-api/controllers/File.php`,
    `bdus-app/src/components/config/ConfigAppForm.vue`
  - `bdus-api/Dockerfile`: GD did not have WebP support compiled in
    (`libwebp-dev` + `--with-webp` were missing) — added, since WebP is the
    recommended target format above
  - Docs: `bdus-docs/guide/setup/main-app-config.md` (new "Images" section),
    `bdus-docs/guide/usage/crud.md`, `bdus-docs/dev/config.md`

- **GeoFace: theme geometries by field value** (#53). A new "Color by"
  dropdown above the map lets you pick a field to theme every geometry
  instead of the flat default color: categorical fields (text, vocabulary,
  select…) get a distinct color per unique value (top 12 by frequency,
  everything else grouped into "Other") with a swatch legend; numeric fields
  get a continuous gradient from the lowest to the highest value in view,
  with a gradient-bar legend. Categorical vs. numeric is auto-detected from
  the actual returned values — no field-type metadata needed. Foreign-key
  fields are excluded from the dropdown (a raw internal id isn't a
  meaningful category). Animated behavior aside, this only recolors point
  circles, lines and polygon fills — polygon outlines stay a neutral border
  for legibility. The choice is persisted per table (in the same `extra`
  config JSON that already holds `fuzzy_date`/`geodata`, no migration) when
  the user has edit rights on that table, and re-applied automatically the
  next time anyone opens that table's map.
  - `bdus-api/controllers/Geoface.php` (`getGeoJson()` `colorBy` param +
    `saveColorField()`), `bdus-api/lib/Bdus/Router.php`,
    `bdus-app/src/views/GeofaceView.vue`
  - Docs: `bdus-docs/guide/system-plugins/geodata.md`

- **File management: rename files, and search by name/id/description/keywords**
  (#59). The **Filename** column is now editable inline, same pattern as
  Description/Keywords — renaming only ever changes this DB label, never the
  physical file (which always lives at `{id}.{ext}`, unaffected by the
  filename), so it's a pure metadata edit with no risk to existing links or
  URLs. A new search box in the toolbar filters the file list by filename,
  description, keywords, or an exact file id, and combines with the existing
  "Orphans only" toggle.
  - `bdus-api/controllers/File.php` (`getFiles()` `search` param,
    `updateFile()` accepts `filename`), `bdus-app/src/views/FilesView.vue`
  - Docs: `bdus-docs/guide/usage/files.md`

### Fixed

- **Bulk photo import (#58): imported photos were saved under the wrong
  filename and 404'd for every viewer.** `Import::importPhotos()` wrote each
  photo to disk under `{original-basename}_{random-hex}.{ext}` *before*
  knowing the new `bdus_files` row's id, then stored that same
  random-suffixed name in the `filename` column — but every consumer
  (`FileGallery.vue`, `FilesView.vue`) builds the file URL as `{id}.{ext}`,
  the same convention every other upload path in the app already follows.
  The file the URL pointed at was never the file that got written, so every
  bulk-imported photo was broken on open, and its `filename` metadata carried
  a meaningless random suffix. Reported by the user against production
  v5.9.5 (a pre-existing bug, not introduced by recent work). Fixed by
  inserting the `bdus_files` row first (to get the real id) before writing
  the physical file, matching `Record::uploadFile()`. While in there: bulk
  photo import now also goes through `Image\Resizer::process()` — the
  configured max-size/format-conversion settings previously applied to every
  other upload path but silently skipped bulk-imported photos entirely.
  - `bdus-api/controllers/Import.php`

- **WebP files (and a few other common formats) showed up in the record file
  gallery as generic file links instead of inline image previews.** The
  `is_image` flag computed when a record is loaded used a narrower,
  out-of-sync extension list (`png, jpeg, jpg, bmp, ico, tif, tiff`) than the
  one used everywhere else (upload, replace, file manager list), which
  already included `gif`/`webp`/`svg`. All five copies of this list across
  `Record.php`/`File.php` are now aligned and extended with `avif` (modern,
  widely supported) and the missing `ico`/`tif`/`tiff` variants.
  - `bdus-api/controllers/Record.php`, `bdus-api/controllers/File.php`

## [5.9.5] - 2026-09-11

### Fixed

- **The Harris Matrix showed a generic "Database error" on any v4→v5-migrated
  app with an orphaned stratigraphic relation.** `getRsMatrix()` resolves
  dangling `bdus_rs` endpoints (relation rows whose `first`/`second` no
  longer match an existing record) through `array_unique()`, which keeps the
  original, non-sequential array keys of the first occurrence of each value;
  PDO's positional parameter binding requires a plain 0-indexed array, so any
  table with **two or more** relations pointing at the same missing id threw
  `SQLSTATE[HY000]: General error: 25 column index out of range` instead of
  rendering. Traced to the actual source: `M030_RsIdsToInteger` — when the
  legacy `rs_field` was a custom column (not the bare `id`) and a stored
  label had no match in the live table, the migration fell back to casting
  the label itself to an integer id instead of dropping the unresolved row,
  silently turning an already-orphaned v4 stratigraphic reference (e.g. a
  renumbered or deleted US) into a `bdus_rs` row dangling off an unrelated or
  non-existent id. `getRsMatrix()` now re-indexes before binding and drops
  any relation whose endpoint doesn't resolve to a real record; the
  migration now drops genuinely unresolvable rows instead of guessing.
  Found on the `suasa` v4→v5 migration.
  - `bdus-api/controllers/Record.php`,
    `bdus-api/lib/DB/System/Migrations/M030_RsIdsToInteger.php`

## [5.9.4] - 2026-09-09

### Fixed

- **Panels with a fixed light background in dark mode.** The neutral
  `--p-surface-0 / -50 / -100 / -200 / -300 / -400 / -800` scale was a
  static light-only ramp in `prime-theme.css` whose `.dark-mode` block never
  actually inverted, so anything painted with it (the Zotero bibliography
  panel, the osteology plugin's SVG + table + tooltip, the derived chrono
  distribution track, the GeoFace temporal bar, the Assemblages pivot table,
  Import and New App) showed light surfaces and near-invisible text on the
  dark page. The scale is now driven live by `ThemeTokenBridge.vue` from
  AntD's own dark-aware fill/background tokens (`colorFill*`,
  `colorBgContainer`, `colorBgSpotlight`), and the static block is gone —
  roughly 50 call sites across ~11 files start rendering correctly in dark
  mode with no per-site change.
  - `bdus-app/src/components/ThemeTokenBridge.vue`,
    `bdus-app/src/assets/prime-theme.css`,
    `bdus-app/src/components/record/osteology/OsteologySvg.vue`
    (tooltip text colour), `bdus-app/src/components/record/ZoteroSection.vue`

- **The Harris Matrix "Chronological" layout was unusable.** It repositioned
  *every* node onto an absolute year axis, so undated nodes collapsed together
  and the readable stratigraphic structure was lost; the `dagre` layout also
  ran synchronously inside the Cytoscape constructor, so the `layoutstop`
  handler that carried the second pass never fired, the SVG year axis stayed at
  its initial 400 px height, and edge labels piled up on the long vertical
  edges. The mode now leaves the dagre layout intact and only **stretches or
  squashes it vertically**: a monotone piecewise-linear map `f(dagreY) →
  finalY` is pinned at the dated nodes (`f(dagreY) = yearToY(midpoint(from,
  to))`, or the known bound for ante/post quem) and applied to every node, so
  rank order is preserved and no two ranks coincide. Dated nodes whose year
  runs backwards against the stratigraphy are dropped from the anchor set
  (their nodes float with the topology); a minimum segment slope keeps a tight
  cluster of dated nodes from overlapping (they drift slightly off their exact
  year instead). Dated nodes are outlined green, undated amber; edge labels are
  dropped in this view; the SVG axis is driven by a `ResizeObserver` and gated
  on a `ready` flag. The stratigraphic layout is untouched.
  - `bdus-app/src/components/record/RsGraphChrono.vue`

- **Three Harris Matrix strings showed a literal `{0}` / `{1}` / `{2}`.** The
  `t()` helper only interpolates `%s`, but `chrono_undated_section`,
  `rs_edit_hint_second` and `rs_delete_confirm` used `{n}` placeholders, so the
  count / node label / relation names were never substituted.
  - `bdus-app/src/locale/en.json`, `bdus-app/src/locale/it.json`

- **The configuration screen was unusable on phone-sized viewports.** Below
  1024px the primary app sidebar already collapses into a drawer, but the
  config module's own section sidebar (`ConfigSidebar`) stayed inline at its
  fixed 220px, leaving the settings panel squeezed into what little width
  remained — `ConfigView`'s `.cfg-shell` had no responsive rules at all. It
  now behaves as a mobile master/detail view: with no section chosen the
  section list fills the screen (no drawer, no bar, so the first thing you
  see is the list rather than an empty pane); once a section is open the list
  folds into a left drawer, a slim top bar (hamburger + current section name)
  appears, and the settings panel takes the full width. Picking an entry
  closes the drawer; returning to the list resets it. Desktop (≥1024px) is
  unchanged, and no new i18n keys are needed — the bar reuses the existing
  section labels.
  - `bdus-app/src/views/ConfigView.vue`

- **Toggle switches in the table-settings panel rendered as stretched pills**
  instead of AntD's normal ~44px track. The *Is plugin?* switch and the
  *Stratigraphic relations*, *Geodata* and *Zotero* system-plugin switches sit
  directly inside `.cfg-form-field`, a `flex-direction: column` container, so
  they inherited its default `align-items: stretch` and grew to the full column
  width (height was unaffected). Same cause and fix as the *Allow
  self-registration* switch in App settings (5.9.x): a `.cfg-switch` class with
  `align-self: flex-start`, scoped to those switches. The fuzzy-date, osteology
  and radiocarbon switches were already fine — they live inside a
  `.cfg-input-action` row flex that hosts their busy spinner.
  - `bdus-app/src/components/config/ConfigTableForm.vue`

### Documentation

- **The fuzzy-date / chronology pages were realigned with the v5 code** after a
  source verification done for an external article. The parser (century
  qualifiers, grammar, "no year zero"), `_chrono_overlap` and the GeoFace year
  slider (−3000..2000, step 25) were confirmed accurate as written; the
  discrepancies fixed were:
  - `guide/usage/chrono.md` — translated to English (it was the only
    non-English page) and corrected: in the Chronological Timeline the bar
    **colour encodes the table** and **certainty is the bar opacity** (the page
    had it the other way round); rows are one-per-record under a table header,
    not one-per-table; the hover tooltip also shows the table name, the
    `chrono_label` string and the period. The *Derived chronological
    distribution* is an intensity density band, not a variable-height 60-bin
    histogram, and the whole band is a single link filtered by the relationship
    (not one link per bin/time interval).
  - `guide/system-plugins/fuzzy-date.md` — `chrono_certainty` is `INTEGER`
    `1`/`2`/`3` shown as Certain / Probable / **Uncertain** (not a `VARCHAR`
    with a "possible" value); `chrono_label` stores the chronology string as
    typed, not a free-text label; the Harris Matrix absolute chronological
    layout ships now (dropped "coming soon", linked to `rs.md`); the certainty
    filter example uses `=2`.
  - `guide/system-plugins/rs.md` — the "Absolute chronological timeline"
    section rewritten to match the shipped behaviour (the stratigraphic layout
    is stretched/squashed, not rebuilt; dated units green / others amber;
    contradictory dates are left unpinned; relation labels hidden).
  - `guide/system-plugins/geodata.md` — documented the GeoFace **Temporal
    filter** (year slider + `_chrono_overlap`), previously undocumented on that
    page.

### Tests

- **The demo seed's `us` chronology contradicted its own stratigraphy**, so
  the new Harris Matrix "Chronological" layout could not be checked against
  real data. On the Colle Oppio chain `US003 → US008 → US012` (oldest to
  newest, read from the `rs/relation` blocks via `useRsRelations`' swap rules)
  the dated units ran 300/450, 1/200, −700/−500 — fully reversed, so every
  covering relation was violated. `US003` is left as it was (300/450 "Tardo
  Antico" — its radiocarbon sample in 19i-ter and the Aucissa brooch REP003
  anchor it late Roman) and the two younger units are moved after it: `US008`
  1/200 "Romano" → 340/460 "Tardo Antico", `US012` −700/−500 "Ferro" →
  400/520 "Tardo Antico", with the core `periodo` of both realigned to match
  `chrono_period`. Midpoints are now monotonic (375 ≤ 400 ≤ 460), the
  `chrono_certainty` mix is unchanged, and the other dated units (US021,
  US024, US026, US028) and the dated finds already satisfied their edges. No
  schema, endpoint or hurl-assertion change.
  - `bdus-api/tests/api/19_seed_demo.hurl`

## [5.9.3] - 2026-09-07

### Fixed

- **An unauthenticated visit to `/{app}` dropped the application on the way to
  the login screen.** The redirect went to bare `/login`, so a visitor who had
  just named the application in the URL had to find and re-select it in the
  dropdown — an oversight in the URL design: every other app-specific page is
  `/{app}/…`, but the login it bounced you to was not. The login route is now
  app-scoped too: `/{app}` (and any deep link under it) redirects to
  `/{app}/login`, which opens with that application already selected. The URL
  is also shareable — `https://host/{app}/login` lands a colleague ready to
  type their credentials. Bare `/login` is unchanged and still lists every
  application; an unknown app segment falls back to it.
  - `bdus-app/src/router/index.js`: new public route `/:app/login` (same
    `LoginView` component); the auth guard now carries `to.params.app` into
    the redirect target.
  - `bdus-app/src/views/LoginView.vue`: pre-selects the app named in the route
    (matched by `db`) once the app list has loaded.

## [5.9.2] - 2026-09-07

### Fixed

- **GeoFace showed the base map but no record/site geometries on any deployed
  install** (worked in local dev). `maplibre-gl` 6.x starts its GeoJSON /
  vector-tile Web Worker at runtime from a sibling URL built as
  `new URL('./maplibre-gl-worker.mjs', import.meta.url)`, with the filename
  chosen dynamically — so Rollup's static worker detection never sees it and
  `vite build` left `maplibre-gl-worker.mjs` out of the bundle. In the browser
  the bundled maplibre chunk sits in `/assets/`, its `import.meta.url` resolves
  there, and the follow-up request to `/assets/maplibre-gl-worker.mjs` 404'd →
  the SPA nginx fallback returned `index.html` as `text/html` → the module
  worker was blocked (`X-Content-Type-Options: nosniff`) → GeoJSON sources were
  never parsed, so nothing drew, while the raster base layer (no worker) still
  rendered. The API response was fine throughout — the data reached the browser,
  maplibre just could not process it. Local dev was unaffected because
  `optimizeDeps.exclude: ['maplibre-gl']` serves the package raw from
  `node_modules`, where the worker is a real sibling of `maplibre-gl.mjs`; the
  earlier dev-only fix (`4a0a6db4`) assumed `vite build` bundled the worker
  through an unaffected path, which is not true for maplibre 6.x.
  - `bdus-app/vite.config.js`: new build-only `copy-maplibre-worker` plugin
    copies `maplibre-gl-worker.mjs` and the `maplibre-gl-shared.mjs` chunk it
    imports (by that exact relative name) verbatim from `node_modules` into
    `dist/assets/`, so the runtime URL resolves to a real file. No new
    dependency; `maplibre-gl-shared.mjs` (~490 kB, ~130 kB gzip) is duplicated
    alongside the copy already inlined in the app bundle — maplibre's own split.
  - `bdus-app/nginx.conf.template`: `location ~ \.mjs$` forces a JS MIME type
    regardless of the base image's `mime.types` version and returns a real
    `404` for a missing `.mjs` instead of the SPA HTML fallback.

## [5.9.1] - 2026-09-07

### Fixed

- **A record whose stored text carries a stray non-UTF-8 byte no longer comes
  back as an empty response.** `Bdus\Controller::returnJson()` did
  `echo json_encode($data)` unchecked; on malformed UTF-8 `json_encode()`
  returns `false`, so the endpoint emitted a `200` with a zero-byte body and
  **no log line** — not a fatal, so `index.php`'s shutdown safety net never saw
  it — and the SPA failed with `JSON.parse: unexpected end of data at line 1
  column 1`. Hit on a real v4→v5 migration: a table whose bearing column still
  held Latin-1 `°` (`0xB0`) bytes, so every affected record was unreadable
  while the list, the empty-record form and clean records worked. `returnJson()`
  now encodes with `JSON_INVALID_UTF8_SUBSTITUTE` (bad byte sequences become
  U+FFFD and the record stays readable) and, if the encode still fails
  (recursion, depth), logs `json_last_error_msg()` and returns a
  `{ "status": "error", "code": "json_encode_failed" }` envelope with `500` —
  never an empty body. New `tests/Unit/ControllerReturnJsonTest.php`.

## [5.9.0] - 2026-09-06

### Changed

- **BREAKING — the API is now application-scoped in the URL: `/{app}/api/…`.**
  The application name is the first path segment, matching the SPA
  (`/{app}/data`, `/{app}/record/…`) and the asset trees
  (`/projects/{app}/…`). The pre-5.9 form — a bare `/api/…` with the
  application taken from the JWT or a `?app=` query parameter — has been
  **removed**.
  - **bdus-api.** New `Router::resolveRequest()` splits an optional leading
    `/{app}` segment from the request path (memoised; also consumed by
    `lib/bootstrap.php`, which resolves `APP` from it before anything else).
    FastRoute still matches the bare `/api/…` path, so the route table is
    unchanged. Only four genuinely instance-level endpoints stay bare —
    `Router::APP_INDEPENDENT`: `GET /api/auth/apps`, `POST /api/new-app`,
    `GET /api/new-app/status`, `GET /api/info`. The rest of `/api/auth/*` —
    `login`, `register`, `password-reset`, `refresh`, `logout`, **oauth** — is
    app-scoped. The router enforces the contract both ways: an app-scoped
    endpoint without the prefix → `404 app_prefix_required`; an app-independent
    endpoint *with* a prefix → `404 app_prefix_not_allowed`. When the URL
    application and the Bearer token's application disagree, `lib/bootstrap.php`
    returns `403 app_mismatch` (a token is signed with one app's secret and
    never verifies against another).
  - **OAuth** callback URL becomes `/{app}/api/auth/oauth/{provider}/callback`
    (no `?app=` query — the signed `state` already carries the app). Each app's
    OAuth client needs this redirect URI registered in the Google / ORCID
    console; the app already needs its own client there
    (`projects/{app}/config.json`).
  - **bdus-app.** `src/api/index.js` prefixes every REST path with the current
    `/{app}` (from the first URL segment) via `scopedPath()`, except the four
    instance-level endpoints and paths a caller already scoped. Pre-app views
    (`LoginView`, `OAuthCallbackView`) pass `/${app}/api/auth/...` explicitly.
    New `apiUrl()` builds an app-scoped absolute URL for `window.open`
    navigations (CSV export, backup download). A `403` whose body code is
    `app_mismatch` is handled like a `401` (clear token → `/login`).
  - **Proxies.** `bdus-app/nginx.conf.template` and `vite.config.js` gain a
    `^/…/[^/]+/api/` regex rule alongside the existing `/api/` one — with a
    negative lookahead so it never swallows Vite's own dev roots
    (`/src/api/index.js`) or built assets.
  - **External API consumers** must move to `https://host/{app}/api/…`. An API
    key is bound to one application.
  - OpenAPI `servers` now offers `/{app}` (app-scoped) and `/` (app-independent);
    docs (`dev/frontend.md`, `dev/architecture.md`, `dev/oauth.md`,
    `dev/widget-api.md`, `guide/api/`) updated. New tests:
    `tests/Unit/RouterResolveRequestTest.php` and hurl phase
    `42_app_scoped_api.hurl`; the existing hurl suite was migrated to the
    prefixed form.
  - **Deploy checklist:** confirm the edge reverse proxy has no `location /api/`
    rules of its own (host-based `proxy_pass` needs no change); `grep` deployed
    `projects/*/widgets/` for hard-coded `/api/` fetches.

### Fixed

- **v4→v5 upgrade: a leftover `geodata` relation broke every `places` record.**
  An app that had a per-app `geodata` table in v4 (before geodata became the
  shared, multi-tenant `bdus_geodata` in M037/M038) came out of the upgrade with
  a `bdus_cfg_relations` row `geodata.id_link → places.id`, imported verbatim
  from the v4 `data.json` by `M011`. `geodata` is no longer a real table, so
  `Config\LoadFromDB` turned the row into `tables.places.link[]` and
  `Record\Read::getLinks()` then ran `SELECT count(id) FROM geodata …` →
  `no such table: geodata` → `GET /api/record/places/{id}` returned
  `{status:error, code:db_error}` for *every* `places` record (the list and map
  views were unaffected — they read `bdus_geodata` directly). Fixed on three
  layers: **`M043_DropDanglingCfgRelations`** deletes any relation row whose
  `from_tb`/`to_tb` is not a real, non-`bdus_` table (idempotent; a clean app
  has none); `Config\LoadFromDB::tables()` now drops such a row in memory too,
  so a hand-inserted one can never resurface as a link; and
  `Record\Read::getLinks()` / `getBackLinks()` skip (and log) a link whose
  target table is missing instead of letting the error abort the whole read.
- **v4→v5 upgrade: migrated apps returned no geometry on a record.** The upgrade
  fills `bdus_geodata` (through the geoface import) but never set
  `bdus_cfg_tables.extra.geodata`, which `Record\Read` checks
  (`tables.{tb}.geodata`) before attaching geometry to
  `GET /api/record/{tb}/{id}`. A clean v5 app has `extra = {"geodata":"1", …}`;
  a migrated one did not, so the record view always showed `geodata: []` even
  though the map worked. **`M044_DeriveGeodataFlag`** backfills the flag for
  every table that has rows in `bdus_geodata`, merging into `extra` without
  touching other keys (idempotent).
- `DB\Verify\MigrationVerifier` gained two checks for the above: every
  `bdus_cfg_relations` endpoint must resolve to a real, non-system table
  (`cfg_relations_resolvable`), and every `bdus_geodata.table_link` table must
  carry the `extra.geodata` flag (folded into `geodata_integrity`).
- **`test.sh --setup --tests --seed` in one run aborted the demo seed.** Hurl
  phase 40 (`chrono_density_path`) activated `fuzzy_date` on the shared demo
  table `reperti` — which auto-creates the `chrono_*` columns — and never
  deactivated it, unlike every other phase that mutates schema. The phase 19
  seed then re-added those fields explicitly and stopped on
  `fld_already_available`. Phase 40 now tears the flag down again (step 40k), so
  it leaves `reperti` exactly as phase 03 built it. Test-harness only — no CI
  job runs this flag combination; `--setup --tests` and `--setup --seed`
  separately were always green.
- **Docs:** the "new app anatomy" system-tables list was missing
  `bdus_assemblage_analyses` and `bdus_cfg_indexes` — it now lists all 24
  tables `create-app` builds.

## [5.8.5] - 2026-09-06

### Fixed

- **The record list could 500 with `no such column` after opening a second
  database in the same browser.** The data view remembers each table's visible
  columns in `localStorage`, but the key was keyed only by table name — not by
  application. Two databases that both have, say, a `siti` table with different
  columns would then share the preference: a column picked while looking at one
  (`siti.nome`) was replayed against the other (whose site name field is
  `toponimo`), the frontend sent `columns=…,nome,…` to the record endpoint, and
  the query built `SELECT siti.nome …` → `SQLSTATE[HY000] … no such column`.
  Two independent fixes:
  - **Backend:** `getRecords` now drops any requested column or `sort_field`
    that is not a real field of the table (previously only stray characters
    were stripped, and unknown names went straight into the SQL). An unknown
    column is ignored; an unknown sort field falls back to the table's default
    order; `QueryFromRequest` enforces the same as a last line of defence. A
    stale or hand-crafted request can no longer turn into a failed list.
  - **Frontend:** every `localStorage` preference is now namespaced per
    application — `bdus:<app>:<key>` — so column layouts, the record-view
    column count, the chosen template, dark-mode and UI language belong to one
    database and never leak into another opened at the same origin. The app id
    is taken from the URL path (`/<app>/…`). Existing un-namespaced
    preferences are not migrated: they fall back to defaults once, then persist
    under the new key. (The JWT, already isolated per browser tab in
    `sessionStorage`, is unchanged.)

## [5.8.4] - 2026-09-06

### Fixed

- **v4 → v5 major upgrade aborted on an orphaned file link.** Migration
  `M033_migrate_legacy_file_links` copies leftover file↔record links from
  `bdus_userlinks` into `bdus_file_links`. If a v4 database contained a
  `'files'` link whose file id no longer existed in `bdus_files` (v4 ran SQLite
  without foreign-key enforcement, so deleted files left dangling links behind),
  the copy hit the `bdus_file_links.file_id` foreign key and the whole upgrade
  failed with `upgrade_failed`. The migration now skips links to a missing file
  while still purging those dead rows from `bdus_userlinks`.

## [5.8.3] - 2026-09-06

### Fixed

- **The API could answer with a raw error page instead of JSON.** Any failure
  that a `try/catch` cannot intercept — `die()`/`exit()` with a message (e.g.
  the bootstrap check for a non-writable `projects/<app>/files` directory), or a
  true fatal such as out-of-memory or a timeout — escaped the handler in
  `index.php` and reached the client as plain text with an HTML content type,
  which the frontend then failed to parse. `index.php` now installs a
  `register_shutdown_function` safety net and every exit path funnels through a
  single emitter, so **every** response leaving the API is a JSON envelope
  (`{ status: 'error', code, message }`) with `Content-Type: application/json`
  and a human-readable `message`; internal detail is kept to the server log and
  the `debug` field (only when `BRADYPUS_DEBUG=1`). The dispatcher and 405
  responses carry a `message` too, and the frontend gains `server_error` /
  `dispatch_error` / `method_not_allowed` locale strings. This does not change
  *why* a directory might be unwritable — only how the API reports it.

- **Docker entrypoint silently swallowed a failed `chown`.** The startup
  `chown -R www-data` on `cache/`, `logs/` and `projects/` ended in `|| true`,
  so when it failed (e.g. a volume mount whose ownership the container cannot
  change) the container still started and the first symptom was a write error
  deep inside a later request. It now logs a clear `WARNING: chown … failed`
  line to the container log instead of hiding it.

## [5.8.2] - 2026-09-05

### Fixed

- **Postgres table lookups leaked across schemas.** `DB\Inspect\Postgres::tableExists()`
  and `tableColumns()` queried `information_schema` without filtering by
  schema, so a project table sharing a name with something in a different
  schema of the same database (e.g. an externally-maintained `gis` schema)
  produced a false "already exists" instead of being created. Both now scope
  to `current_schema()`.

## [5.8.1] - 2026-09-05

### Added

- **Users list: show which OAuth provider a user signed in with.** Now that
  an identity can be linked or self-signed-up without an admin pre-setting
  `oauth_sub` by hand (see 5.8.0), there was no way to tell from the UI who's
  linked to what. A small Google/ORCID icon now appears next to the name when
  set.

## [5.8.0] - 2026-09-05

### Added

- **OAuth: recover from "no account linked" instead of a dead end.**
  ORCID never exposes an email, so a first-time ORCID sign-in with no
  matching account used to just fail with "contact an administrator" — even
  Google, which auto-links by email, hit the same dead end for a genuinely
  new user. The callback now offers two paths: sign in with an existing
  account's password to link this identity to it, or (when self-registration
  is enabled) create a new account with just an email, gated the same as
  email self-registration and left password-less unless a future reset sets
  one.

### Fixed

- **Login page: unreachable bottom on long forms / small screens.**
  `.login-wrapper` relied on `min-height: 100vh` while `html`/`body` enforce
  `overflow: hidden` app-wide, so content taller than the viewport (long
  forms, small screens) was clipped with no way to scroll to it. The wrapper
  is now bound to the viewport height with its own `overflow-y: auto`.

## [5.7.0] - 2026-09-05

### Added

- **OAuth2/SSO credential UI.** Google/ORCID `client_id`/`client_secret` were
  only ever configurable by hand-editing `projects/{app}/config.json` — the
  login flow itself (`Controllers\OAuth`) has existed since v5.5.0, but no
  admin UI exposed it. **Config → App settings → OAuth2 / SSO** now has both
  fields per provider, a read-only **Redirect URI** computed for that app (the
  exact value to paste into the provider's console), and an **Enabled** badge
  once both fields are filled in.

- **Custom brand colour.** Alongside the eight named swatches, **Config → App
  settings → Appearance** now has a ninth, round colour-picker control (opens
  the browser/OS colour picker) plus a hex text field for typing or pasting a
  value directly — useful for matching an institution's own colour exactly.

### Changed

- **Transactional emails redesigned.** Password-reset and registration emails
  were bare `<p>` tags with a plain link and a blunt tone ("You requested…").
  Rewritten around a shared, minimal header/footer layout with a proper
  button, a plain-text fallback URL, warmer copy, and the recipient's name in
  the greeting where available. Markup stays inline-styles-only — no external
  images/fonts — for both email-client compatibility and because heavier
  markup is itself a common spam-filter signal.

### Fixed

- **App settings: the "Language" field was never wired to anything.** It's
  existed since the v5 config panel was first built, but neither
  `getAppProperties()` nor `save_app_properties()` ever read or persisted it —
  any value picked in the UI was silently discarded on save. Added
  `bdus_cfg_app.lang` (M042) and put it to actual use: a browser with no
  stored locale preference yet now adopts it as the app's default UI language
  on first login.

- **App settings: 7 of 8 colour swatches were invisible.** They read their
  background from `var(--p-{name}-500)`, a CSS custom property the app only
  ever defined for "blue" (kept for an unrelated badge/tag use) — Indigo,
  Violet, Emerald, Teal, Amber, Rose and Slate resolved to nothing and
  rendered as blank circles. Swatches now read the hex straight from the same
  map that already drives the real theme colour.

- **App settings: the "Allow self-registration" switch rendered stretched to
  ~250px wide** instead of its normal ~44px track — a column-flex parent with
  no `align-self` override on the switch. Scoped the fix to the switch itself
  rather than the shared layout rule every other field in the form also
  relies on.

- **GeoFace: record/site geometries never rendered in local dev.**
  maplibre-gl's tile-processing worker script wasn't served correctly by
  Vite's dependency pre-bundling (`vite dev` itself logged the missing file
  and suggested the fix) — the base raster layer doesn't need that worker so
  it kept rendering, masking the failure as "just the geometries are
  missing". Excluded maplibre-gl from `optimizeDeps`. Dev-server-only;
  `vite build` was never affected.

- **Deploy: `RESEND_API_KEY`/`MAIL_FROM_*`/`BRADYPUS_*` silently ignored
  `.env` overrides.** `bradypus.yml` and `docker-compose.prod.yml` hardcoded
  these as literal values in the `api` service's `environment:` block instead
  of interpolating from `.env`, despite the file's own header comment
  advertising them as overridable that way. A production instance with
  `RESEND_API_KEY`/`MAIL_FROM_ADDRESS` genuinely configured still reported
  email as unavailable, no matter how the container was restarted or
  recreated.

- **Reset-password button enabled on the first keystroke** instead of once
  the password actually meets the 8-character minimum the backend enforces
  anyway; the requirement is now also shown as a hint under the field. Also
  fixed a duplicate `reset_password` locale key (left over from unused v4
  email-template strings) that was shadowing the real translation — in
  Italian, the shadowed value also had a typo.

- **Theme toggle could never actually reach "system" mode.** `useDarkMode.js`
  has tracked a three-way mode (light/dark/system) since v5.6.0, but the
  toggle button only ever rendered two icons and cycled exclusively between
  light and dark. It now cycles light → dark → system, with a distinct icon
  for "system".

## [5.6.0] - 2026-09-04

### Added

- **Password reset and self-registration, via a transactional email provider.**
  Neither flow had ever actually been ported to v5 — `addUser()`/`sendToken()`/
  `changePwd()` weren't wired into the router at all, and the v4 reset-token
  mechanism was never verified server-side (a base64 encoding of the user's own
  row, not a random token). Rebuilt from scratch: `RESEND_API_KEY`/
  `MAIL_FROM_ADDRESS`/`MAIL_FROM_NAME` env vars configure one
  [Resend](https://resend.com) account per instance (covers every app hosted on
  it); a random 32-byte reset token, only its SHA-256 hash stored, single-use,
  expires in one hour, resets any anti-brute-force lock (v5.5.0) on success.
  Self-registration is an explicit per-app opt-in (**Config → App settings →
  Allow self-registration**, off by default) and creates the account at the
  **Pending** privilege level, same as before — no access until an admin
  reviews it. Both features report themselves as unavailable, instead of
  failing silently, when the instance hasn't configured email at all. See
  [Login & authentication](https://docs.bdus.lad-sapienza.it/guide/usage/authentication)
  in the docs guide.

- **Filter box in the Users list** once it grows past 7 users — matches name
  or email as you type, same pattern as the Vocabularies panel.

- **Three-way theme mode** (light/dark/system) — `useDarkMode.js` now follows
  the OS preference live instead of only reading it once at page load. Only
  light/dark are reachable from the toggle button for now; `system` is what a
  fresh install defaults to.

### Fixed

- **`Manage::getBySQL()` reads that assumed every column already existed**
  could break with a SQL error on an app that hadn't applied a pending
  migration yet — migrations only run after a successful login, so this hit
  `Login::authenticate()`, `OAuth::resolveUser()`, and the admin user list
  before anyone got the chance to apply the upgrade. New
  `Manage::getBySQLSafe()` tolerates columns that don't exist yet instead of
  failing the whole query.

## [5.5.0] - 2026-09-04

### Fixed

- **No throttling on failed login attempts.** `Login::authenticate()` had no
  limit on failed attempts; the only defense was nginx `limit_req` on the
  reverse proxy, leaving shared-hosting/bundled-stack installs without a
  configurable proxy fully exposed to credential brute-forcing. 5 consecutive
  failures now lock the account for 15 minutes (per-email, not per-IP — the
  real client IP can't be trusted without a reverse proxy in front, and
  locking the targeted account is what actually stops a brute-force); a lock
  that has expired is cleared on the next attempt instead of accumulating,
  and a successful login resets the counter. New `account_locked` error
  code, checked before the password hash so a locked account never reaches
  `Password::verify()`.

- **`bdus-app`: `maplibre-gl` bumped to 6.6.0** (from 5.24.0). v6 dropped the default
  export — `GeofaceView.vue` imported `maplibregl` as a default export, which broke
  `npm run build` with `[MISSING_EXPORT] "default" is not exported by
  ".../maplibre-gl.mjs"`. Fixed to `import * as maplibregl from 'maplibre-gl'` — the
  only default-import call site in the app (grep-confirmed). Audited the rest of the
  v5→v6 breaking-change surface against actual usage: no `instanceof` on map events,
  no `styleimagemissing`, no `map.transform`, no custom shaders, no double-`JSON.parse`
  on GeoJSON properties, no CommonJS `require` — none present, so no further code
  changes needed. `maplibre-gl-draw@1.6.9` (used for the on-map create/edit/delete
  geometry tool) declares no peer dependency on `maplibre-gl` either way; verified live
  in the browser against a real app (`paths`, 399 geometries) — base map, overlay
  markers, `Popup` (click a feature), `NavigationControl`/`ScaleControl`, and the draw
  control (mounts, no console errors, click-to-toggle mode works) all render and behave
  identically to 5.24.0, zero console errors throughout. Resolves the maplibre-gl v6
  compatibility item that had left Dependabot PR #22 unmergeable.

## [5.4.13] - 2026-09-04

### Fixed

- **Geoface map canvas could stay locked at ~400x300 after loading.**
  `maplibre-gl` reads the container size once at construction; if it gets
  the wrong size at that exact moment the canvas was locked to it forever,
  since nothing ever told the map to re-measure. This made the map
  render tiny inside its correctly-sized container and broke
  click-to-draw geometries (`maplibre-gl-draw`'s hit testing followed the
  same wrong bounds), while click-to-open-popup on existing features kept
  working through a different code path. `GeofaceView.vue` now watches
  the container with a `ResizeObserver` and forces `map.resize()`
  whenever its real size changes.

## [5.4.12] - 2026-09-04

### Added

- **`bin/verify-migration.php` — read-only post-upgrade data verification.**
  Runs `DB\Verify\MigrationVerifier` against a migrated app and reports
  pass/warn/fail per check: every `is_plugin` table linked to exactly one
  existing parent, no multi-tenant plugin data left unsplit, no residual
  `<prefix>__` names in schema or data, `bdus_rs` ids INTEGER and resolvable,
  file attachments moved out of `bdus_userlinks`, geodata links resolvable,
  config↔DB alignment, no leftover SQL views. With
  `--baseline <pre-upgrade.sqlite>` it also diffs row counts table-by-table
  (data-loss and plugin-split conservation), accounting for the known
  exceptions (M021/M037 twins, M030 dropping unresolvable `rs` rows). Exit
  code is non-zero on any failure, so it can gate a production cut-over.
  New `MigrationVerifierTest` (17 cases).

### Changed

- **The v4 → v5 major upgrade now snapshots and self-checks.**
  `Upgrade::runMajor()` first writes a rollback snapshot via the new
  `DB\System\Snapshot` — `projects/<app>/backups/pre-upgrade-<ts>.tar.gz`
  (the whole project dir minus `files/`, `cache/`, `backups/`, `export/`,
  which the upgrade never touches) plus a raw `pre-upgrade-<ts>.sqlite` copy.
  If the snapshot cannot be written the upgrade is **not started**
  (`code: snapshot_failed`). It also tees the whole migration run's log
  (prefix renames, dropped-view DDL, each M0xx, snapshot path, verification
  summary) into `projects/<app>/migrations/v4v5/<ts>/upgrade.log`. After the
  migrations succeed it runs `MigrationVerifier` (baseline = the snapshot's
  SQLite copy) and writes the full report next to the log as
  `migrations/v4v5/<ts>/verify.json`; a compact summary plus the record-dir
  path come back in the response. Verification is advisory only — it never
  turns a completed upgrade back into a failure; the admin decides, snapshot
  in hand. The Login screen's "upgrade complete" panel shows the pass/warn/fail
  counts, any failed check, and the `migrations/v4v5/<ts>/` path to archive
  with the v4 backup. New `SnapshotTest`.
  Note: the snapshot is taken inside `runMajor`, i.e. after `App::start()` has
  already normalised the `<app>__` table prefix (that runs pre-dispatch on
  every request while a major upgrade is pending, so auth can read
  `bdus_users`). It is therefore a valid rollback-and-retry point — prefix
  stripping is idempotent and `config.json` still lacks `bdus_version`, so the
  app is re-detected as v4 and `Migrate::run()` restarts from M001 — but not a
  byte-for-byte pristine v4 archive. A pristine pre-touch backup remains the
  operator's responsibility (copy `projects/<app>/` before first access).

## [5.4.11] - 2026-09-04

### Fixed

- **v4 → v5 major upgrade aborted on apps with hand-written SQL views.**
  `Migrate::run()` now drops every user-defined SQLite view (logging each
  definition at warning level) via the new `Migrate::dropLegacyViews()` before
  the migration loop. Previously a leftover v4 view referencing a column removed
  by a table-recreation migration (M030/M032/M037/M038) made SQLite reject the
  `DROP COLUMN` with "error in view … after drop column", failing the whole
  upgrade with `upgrade_failed`. v5 has no user-defined views — recreate any you
  still need against the v5 schema. Found running the first real production
  upgrade (PAThs). New `MigrateDropLegacyViewsTest`.
- **Migration runner logged spurious `PDOException` stack traces on every fresh
  v4 → v5 upgrade.** `M006_AddApiKeyPrivilege` and `M019_AppSettingsToDB` relied
  on catching a "duplicate column" / "no such table" error for idempotency, but
  the DB layer logs the exception before the migration can swallow it. Both now
  probe with `Manage::tableExists()` / `columnExists()` first (the M029/M031
  idiom), so nothing is thrown.
- **Failed logins wrote the attempted password to `logs/error.log`.**
  `Login::auth()` passed the caught exception object to the logger, whose stack
  trace captured `authenticate($email, $password)`'s arguments in cleartext.
  Expected auth failures (`login_data_not_valid`, `email_password_needed`,
  `app_not_found`) now log a terse email-only line; only unexpected throwables
  get a full trace.

## [5.4.10] - 2026-09-02

### Changed

- **Dependency maintenance** — routine minor/patch bumps, no behaviour change:
  - `bdus-api`: `intervention/image` 4.2.1 → 4.3.2 (`composer.lock` only; the
    `^4` constraint already allowed it — the image-resize path is covered by
    `ImageResizerTest`).
  - `bdus-app`: `vue` 3.5.39 → 3.5.42, `vite` 8.1.4 → 8.2.2, `vue-router`
    5.1.x → 5.3.1, `pinia` 4.0.0 → 4.0.3, `cytoscape` 3.34.0 → 3.34.2,
    `cytoscape-dagre` 4.0.0 → 4.0.1, `marked` 18.0.6 → 18.0.11,
    `@vue/devtools-api` 8.1.5 → 8.2.1. Production build clean; the npm re-resolve
    also pruned stale `@babel/*` transitives.
  - CI actions: `actions/checkout` v5 → v7, `actions/setup-node` v4 → v7,
    `actions/configure-pages` v4 → v6, `actions/upload-pages-artifact` v3 → v5,
    `actions/deploy-pages` v4 → v5.

  Not taken: `maplibre-gl` 5 → 6 — v6 dropped its `default` export, which
  `GeofaceView.vue` relies on; deferred to a dedicated GeoFace pass.

### Documentation

- **"Available since" version badges across the guide** — every user-facing
  feature page in `bdus-docs/guide/` now carries a `<Badge>` on its heading with
  the BraDypUS version that first shipped it, plus inline badges on sub-sections
  added later. The convention is explained on the guide landing page. Also
  corrected `guide/create-app/index.md`, which still described the pre-5.4.7
  "empty `projects/` = anyone can create the first app" behaviour and did not
  mention the 5.4.6 CLI.
- **OpenAPI spec: seven previously undocumented endpoints added** — a full
  route-to-spec reconciliation (`lib/Bdus/Router.php` vs `openapi.yaml`, 171
  method+path pairs) found seven registered but undocumented operations:
  `POST`/`DELETE /api/config/table/{tb}/osteology`, `POST`/`DELETE
  /api/config/table/{tb}/radiocarbon`, `GET /api/vocabularies/usages`,
  `POST /api/record/{tb}/{id}/duplicate`, `DELETE /api/record/{tb}/{id}/plugins`.
  Nothing in the spec was stale.
- **`NewApp` controller docblocks** cited the retired v4 query-string routes
  (`?obj=new_app_ctrl&method=…`); updated to `GET /api/new-app/status` and
  `POST /api/new-app`.

## [5.4.9] - 2026-09-02

### Fixed

- **CLI-created apps were unusable (root-owned).** `docker compose exec` runs as root by default, so `bin/create-app.php` created `projects/<app>/` owned by root and Apache (www-data) could not write to `projects/<app>/files` — login then died with `Directory … is not writable`. `add-app.sh` now runs the CLI as `www-data`, and `bin/create-app.php` `chown`s the tree to `www-data` when it detects it is running as root. To repair an app already created this way: `docker compose exec -u root api chown -R www-data:www-data projects/<app>`.
- **`Undefined variable $dsn` warning** from `DB\DB::validateConnectionData()` for non-sqlite engines (harmless; only visible when PHP warnings are displayed, e.g. under `bin/create-app.php`). `$dsn` is now initialised.

## [5.4.8] - 2026-09-02

### Security

- **`add-app.sh` gives each Postgres app an isolated role.** It used to create the app database owned by the shared `POSTGRES_USER` superuser and hand that superuser's credentials to the app — which BraDypUS then stores in cleartext in `projects/<app>/config.json`, so one leaked config exposed every app's data plus superuser. It now creates a dedicated `CREATE ROLE "<app>" LOGIN` (no superuser, no createdb) owning `CREATE DATABASE "<app>"`, revokes `PUBLIC` `CONNECT`, and passes only that role to the app. The generated password is printed once. `--db-user <existing-role>` (+ `BDUS_DB_PASS`) reuses a self-managed role instead. The superuser stays in the instance `.env`, used only to provision and to back up (`pg_dumpall`). The database name now defaults to `<app>` (no `bdus_` prefix); `--db-name` overrides.

## [5.4.7] - 2026-09-02

### Security

- **App creation now always requires `BRADYPUS_ALLOW_NEW_APP=1`.** Previously a fresh instance with an empty `projects/` directory permitted app creation regardless of the flag, so anyone who could reach a brand-new instance could create the first application and become its admin before the operator ever set the flag. The empty-projects shortcut is removed: set the flag to create the first app (and set it back to `0`), or use the gate-free CLI `bin/create-app.php` added in 5.4.6. The "Create application" button appears only when the flag is `1`.

## [5.4.6] - 2026-09-02

### Added

- **CLI application creation.** `bdus-api/bin/create-app.php` creates an application straight from `DB\System\CreateApp` — no HTTP request, no `BRADYPUS_ALLOW_NEW_APP` gate, no container restart, no exposure window:
  `docker compose exec api php bin/create-app.php --name <slug> --engine sqlite|pgsql|mysql --email <admin> --password-stdin`.
  For pgsql/mysql the target database must already exist. The repo-root helper `add-app.sh <instance-dir> --name … --engine … --email …` wraps it end to end: reads the instance `.env`, creates the pgsql database on the compose `postgres` service if missing, then runs the CLI inside the `api` container (DB password passed via the process environment, not argv).

## [5.4.5] - 2026-09-01

### Changed

- **`bdus-api` image installs Composer dependencies at build time** (`--no-dev --optimize-autoloader`) instead of on every container start. Fresh containers now boot straight into Apache with no runtime network dependency; `vendor/` is `.dockerignore`d and the entrypoint's `composer install` is kept only as a dev fallback for volume-mounted source.

### Security

- **Baseline response headers on the frontend.** The `bdus-app` nginx now sends `X-Content-Type-Options: nosniff`, `X-Frame-Options: SAMEORIGIN` and `Referrer-Policy: strict-origin-when-cross-origin` (the app set none). HSTS and CSP stay on the outer TLS-terminating proxy.

### Fixed

- **`backup.sh` / `restore.sh` picked a `projects_data` volume at random with several instances.** They ran `docker volume ls | grep projects_data | head -n1` — on a multi-instance host `restore.sh` could overwrite the wrong instance. They now auto-detect only when exactly one volume matches; otherwise they refuse and ask for `-p <project>` (targets `<project>_projects_data`). `backups/` is gitignored.
- **Multiple deployments on one host shared a single Docker network.** `bradypus.yml` and `docker-compose.prod.yml` pinned `name: bradypus-net`, so two stacks in different directories joined the same bridge and their identically-named `api` / `frontend` services collided in DNS. The name is dropped: the network is now project-scoped (`<project>_bradypus-net`). Single-instance behaviour is unchanged; the dev and test compose files keep the fixed name (their tooling relies on it).
- **File uploads capped at 2 MB in the shipped images.** The `bdus-api` image ran on PHP's stock `upload_max_filesize = 2M` / `post_max_size = 8M`, and the `bdus-app` nginx had no `client_max_body_size` (so its 1 MB default applied) — a normal photo could not be uploaded out of the box. The image now ships `docker/php-uploads.ini` (64M / 72M / `memory_limit = 256M`) and the frontend sets `client_max_body_size 100m`. See *Deploy › File uploads* for raising it further.
- **Empty changelog in the *Info* view.** The monorepo consolidation moved `CHANGELOG.md` to the repo root, but `Info::getInfo()` still read it from `bdus-api/`, so `changelog_md` came back empty (in the app and in the published image). It now reads the root file, falling back to a copy bundled in the `bdus-api` image (kept in sync by `bump-version.sh`).
- **OAuth login behind a TLS-terminating reverse proxy.** `OAuth::callbackUrl()` derived the scheme only from `$_SERVER['HTTPS']`, so behind a proxy that terminates TLS the `redirect_uri` was built as `http://` while the user was on `https://`, failing the provider's redirect-URI match. It now honours `X-Forwarded-Proto` (first token when several proxies chain), falling back to the direct connection. The bundled `bdus-app` nginx template no longer overwrites `X-Forwarded-Proto` with `$scheme` when proxying to the API — it forwards the value received from an outer proxy.

## [5.4.4] - 2026-09-01

### Changed

- **Monorepo.** `bdus-api`, `bdus-app` and `bdus-docs` are now subdirectories of this repository (full history preserved via `git filter-repo`), not sibling repos. One branch, one `CHANGELOG.md` (this file, moved up from `bdus-api/`), one tag per release. `bump-version.sh` rewritten: one commit + one tag `vX.Y.Z` → `.github/workflows/release.yml` builds both GHCR images (names unchanged, so `bradypus.yml` is untouched); `docs.yml` deploys `bdus-docs/` to Pages. The old per-repo workflows are removed.
- **Docs site moved to `docs.bdus.lad-sapienza.it`** (off the retiring `bdus.cloud`). Repo-URL and doc-link references across READMEs, `CITATION.cff`, `composer.json`/`package.json` metadata, `openapi.yaml` and the install guides updated to the monorepo. Image names (`ghcr.io/lad-sapienza/bdus-*`) unchanged.

### Added

- **Dependabot config** — weekly updates for Composer (`bdus-api/`), npm (`bdus-app/`, `bdus-docs/`) and GitHub Actions, minor+patch grouped.

## [5.4.3] - 2026-09-01

### Changed

- **Routing SPA da hash a history mode** — gli URL passano da `.../#/nome-app/...` a `.../nome-app/...`. `bdus-app`: `createWebHashHistory` → `createWebHistory` in `src/router/index.js`, con shim che riscrive al volo i vecchi link `#/...` (bookmark e citazioni pre-esistenti continuano a funzionare) e `scrollBehavior` che riporta in cima a ogni navigazione; i redirect a `/login` (logout, 401, `major_upgrade_required`) diventano `window.location.assign('/login')` — full reload, teardown pulito della sessione. `bdus-api`: `OAuth.php` redirige a `{origin}/oauth-callback?...` senza `#`.
- **`nginx.conf.template`** — commento aggiornato: il fallback SPA (`try_files ... /index.html`) già serviva i deep-link history mode; chiarito che i prefissi proxati (`/api`, `/index.php`, `/projects`, `/cache`) hanno la precedenza.

### Added

- **Nomi-app riservati** — `CreateApp::validateData()` rifiuta i nomi che in history mode collidono con segmenti gestiti dal web server / API (`api`, `index.php`, `projects`, `cache`, `assets`, `favicon.ico`, `favicon.svg`, `login`, `oauth-callback`, `new-app`), confronto case-insensitive, prima di qualunque scrittura su disco. Nuova costante `CreateApp::RESERVED_NAMES` tenuta in sync con `bdus-app/src/router/index.js` e `nginx.conf.template`. Test: `NewAppCtrlTest::testCreateReservedNameReturnsError`.

## [5.4.2] - 2026-08-16

### Added

- **Operatori filtro `_nstarts_with` / `_nends_with`** — negazione di `_starts_with`/`_ends_with` (già esistenti), aggiunti a `JsonFilter::ALLOWED_OPS`/`buildCondition()` (`NOT LIKE`). Disponibili nella ricerca avanzata di DataView e nel wizard filtri dell'Analisi Assemblaggio, che condivide lo stesso motore `JsonFilter` lato backend.
- **Funzione di aggregazione `COUNT_DISTINCT` nei grafici** — `Chart.php` supporta ora `COUNT(DISTINCT campo)` accanto a COUNT/SUM/AVG/MIN/MAX (nuovo helper `renderAggregate()`, il nome non è SQL valido di per sé), selezionabile nel builder grafici (`ChartPanel.vue`).
- **Opzioni di stile per i grafici** — nuova sezione collassabile "Style options" nel builder grafici: colore, posizione legenda, min/max asse, decimali, orientamento orizzontale. Persistite come blob opaco in `bdus_charts.definition.style`, nessuna modifica allo schema DB.
- **Espansione a schermo intero di un grafico** — bottone "espandi" sul canvas del grafico appena eseguito/salvato in DataView; apre lo stesso grafico in un modal a piena larghezza.

### Fixed

- **Harris Matrix ignorava il filtro di ricerca avanzata/filtro attivo in DataView** — `buildMatrixApiParams()` in `MatrixView.vue` gestiva solo `qt=fast`/`qt=expert`; aggiunti i branch mancanti `qt=advanced` e `qt=filter` (entrambi i formati URL attualmente in uso dalla ricerca avanzata).
- **`MatrixView` non si aggiornava navigando via SPA con parametri di route diversi** (es. cambio tabella o filtro dalla command palette, senza reload completo) — aggiunto un `watch` su `route.params`/`route.query` che ricarica la matrice, stesso pattern già in uso in `ChronoTimelineView`.
- **Scritture di log silenziosamente perse quando condividevano una connessione/transazione con la query che aveva appena fallito (Postgres)** — una query fallita dentro una transazione applicativa lascia la connessione PDO in stato "aborted" fino al `ROLLBACK`; qualunque INSERT successivo sulla stessa connessione, incluso quello del logger, falliva a sua volta silenziosamente (catturato e mandato solo a `error_log()` PHP, mai a `bdus_log`). `LogDBHandler` ora apre una connessione PDO indipendente, dedicata solo alla scrittura dei log.

### Changed

- **Ricerca SQL expert** — aggiunto un hint inline nel pannello che spiega l'assenza di cast automatico al tipo reale della colonna (es. `context_id::integer > 200`), per chiarire l'incoerenza apparente rispetto alla ricerca avanzata (che casta automaticamente).

## [5.4.1] - 2026-08-14

### Fixed

- **`M013_CreateCfgRelations` usava DDL SQLite-only (`AUTOINCREMENT`), bloccava login/upgrade su qualunque app Postgres nuova** — la migrazione creava `bdus_cfg_relations` con `id INTEGER PRIMARY KEY AUTOINCREMENT`, sintassi non valida su Postgres/MySQL: falliva in fase di parsing anche sotto `CREATE TABLE IF NOT EXISTS`, quindi qualunque app pgsql appena creata (che parte con `bdus_migrations` vuota) restava bloccata al primo "Apply migrations". La clausola PK è ora scelta in base all'engine (`SERIAL PRIMARY KEY` / `INTEGER PRIMARY KEY AUTO_INCREMENT` / `INTEGER PRIMARY KEY AUTOINCREMENT`), stessi literal già usati da `Manage::getCreateColumnStatement()` per le tabelle di sistema.
- **Fast search rompeva su Postgres: `LIKE` su colonne INTEGER (`id`/`creator`/`id_link`)** — `QueryFromRequest::fast()` costruiva il `LIKE` iterando su tutti i campi della tabella senza filtrare per tipo; SQLite/MySQL tollerano il confronto testo-intero con cast implicito, Postgres no (`operator does not exist: integer ~~ unknown`). Ora i campi il cui `db_type` non è testuale (INTEGER, FLOAT, TIMESTAMP, BOOLEAN, ecc.) sono esclusi dalla ricerca veloce. Nella stessa modifica, la clausola è passata da concatenazione di stringa con escaping manuale a query parametrizzata (`LIKE ?`), più sicura e corregge anche un bug di escaping su apici nel testo cercato.
- **bdus-app: schermata di upgrade (`/#/<app>/upgrade`) — con molte migrazioni pendenti i bottoni "Apply migrations"/"Skip for now" finivano fuori schermo, irraggiungibili** — `MinorUpgradeView.vue` è una card a pagina intera senza alcun vincolo di altezza; con un elenco lungo di migrazioni pendenti (es. un'app appena creata, che parte con tutte le migrazioni da applicare) la card cresceva oltre l'altezza della finestra e il contenuto in eccesso traboccava senza scrollbar. La card ora ha `max-height: calc(100vh - 4rem)` con layout flex verticale; solo l'elenco delle migrazioni scrolla internamente (`overflow-y: auto`), i bottoni restano sempre visibili in fondo.
- **bdus-app: la ricerca avanzata non si ripristinava navigando direttamente a un URL con filtro (`qt=filter`)** — `applyRouteParams()` in DataView.vue gestiva i branch `qt=fast` e `qt=expert` ma non `qt=filter`, nonostante `runAdvancedSearch()` scrivesse esattamente quel formato in URL; navigando direttamente a un link con filtro avanzato (bookmark, condivisione) la pagina restava sulla fast search vuota. Il fix va oltre il solo ripristino dei risultati: introdotto un nuovo formato URL (`qt=advanced`) che persiste anche le righe originali del form di ricerca avanzata, non solo il filtro già compilato — al ripristino (da URL, o tornando indietro da un record) sia l'etichetta ("Advanced search") sia il form mostrano fedelmente i criteri usati, non solo i risultati.
- **Tabelle plugin potevano ricevere relazioni extra dal pannello "Relations", generando link morti in "Linked records"** — una tabella plugin (es. un conteggio agganciato via `id_link` a una tabella) poteva ricevere anche una FK ordinaria verso una tabella diversa dal suo genitore; quella tabella mostrava poi un "Linked records" verso il plugin, ma cliccandolo falliva silenziosamente (le tabelle plugin sono escluse da `GET /api/tables`, quindi non sfogliabili). `Config::saveRelation()` ora rifiuta qualunque relazione che coinvolga una tabella plugin fuori dal suo `id_link` verso il genitore; `LoadFromDB::tables()` filtra anche difensivamente eventuali relazioni già presenti nel DB da prima di questo fix. I lookup verso altre tabelle (dropdown, ricerca) restano possibili tramite `id_from_tb` sul campo, che non richiede una relazione formale.

## [5.4.0] - 2026-08-13

### Added

- **Percorso configurabile per la distribuzione cronologica derivata** (`chrono_density_path`) — il pannello "Distribuzione cronologica derivata" (`ChronoDensityPanel.vue`, `GET /api/chrono/related/{tb}/{id}`) prima interrogava solo `bdus_cfg_relations` per un singolo hop automatico (figli diretti con `fuzzy_date` attivo), senza modo di raggiungere un nipote (es. da `siti`, i `reperti` collegati via `us`, non direttamente). Ora è possibile configurare per tabella, da Config → Tabelle, una catena fissa di nomi tabella (`extra.chrono_density_path`, stesso meccanismo JSON già usato da `geodata`/`zotero`/`fuzzy_date`, nessuna migrazione DB) — ogni tabella della catena deve essere figlia diretta della precedente via una relazione FK reale in `bdus_cfg_relations`; solo l'ultima tabella deve avere `fuzzy_date` attivo, le intermedie no (possono fare solo da ponte). Validazione lato server in `Config::save_tb_data()` (hop coerenti con lo schema, nessuna ripetizione/tabella radice nel percorso, profondità massima 8, ultima tabella con `fuzzy_date`) più mirror lato client per feedback immediato. `Chrono::related()` riscritto per seguire la catena hop per hop quando configurata, restituendo un filtro di click-through già pronto (`{fk_col: {_eq: id}}` per il caso automatico a un hop, `{id: {_in: [...]}}` con gli id calcolati server-side per un percorso multi-hop) — comportamento automatico invariato quando nessun percorso è configurato, nessuna regressione per le app esistenti. Copertura: 9 nuovi integration test (`ChronoDensityPathTest`), fase hurl dedicata (40) sulla catena reale `siti → us → reperti`.
- **`Config::deactivateRadiocarbon()`** (`DELETE /api/config/table/{tb}/radiocarbon`) — l'attivazione del plugin di datazione al radiocarbonio era a senso unico (nessun modo di disattivarlo da UI/API). Nuovo endpoint che rispecchia il principio "solo configurazione, dati preservati" già usato da `deactivateFuzzyDate()`/`deactivateOsteology()`: azzera `plugin_of` sulla config della tabella plugin `{tb}_radiocarbon` (mai `is_plugin`, che resta sempre `1` — quel flag marca la tabella come "a forma di plugin" indipendentemente da chi la possiede, cambiarlo la classificherebbe male ovunque nel sistema, non solo per questo genitore). Con `plugin_of` azzerato, la tabella smette di comparire nell'elenco `plugin[]` derivato della tabella padre (quindi non viene più caricata in lettura/modifica) — tabella fisica e dati restano intatti; riattivando, `plugin_of` viene ripristinato e i dati precedenti tornano visibili. Copertura: 5 nuovi integration test in `RadiocarbonCtrlTest` + estensione della fase hurl 39.

- **Rimossa la colonna fisica `plugin_of` da `bdus_cfg_tables`** — resa dato morto dalla derivazione basata su `bdus_cfg_relations`, ora droppata fisicamente (`M036_DropPluginOfColumn`, guardia `columnExists` per non rompere le installazioni già a schema aggiornato). `ToDB::upsertTable()`, l'import v4 (`M011_ConfigToDb`) e il backfill (`M021_FixPluginOf`) non ci scrivono più — l'attacco genitore/figlio si registra solo in `bdus_cfg_relations`, tramite un nuovo helper condiviso (`PluginTableSplitter`) che estrae la logica di creazione delle tabelle gemelle usata da entrambe le migrazioni. Nuova migrazione `M037_SplitMultiTenantPluginData`: per le app già migrate da v4 anni fa (prima che il fix del caso multi-genitore in `M021_FixPluginOf` esistesse), ispeziona fisicamente `table_link` per ogni tabella plugin già agganciata e stacca in tabelle gemelle i tenant extra rimasti invisibili, senza toccare il genitore già configurato. Copertura: nuovi `M035MigrationTest`/`M036MigrationTest`/`M037MigrationTest`, `M021MigrationTest` riscritto per verificare `bdus_cfg_relations` invece della colonna.

- **Rimossa la colonna `table_link` da ogni tabella plugin generica** — con una tabella fisica per genitore (dal lavoro sopra), `table_link` era diventata una costante ripetuta su ogni riga, ridondante con `bdus_cfg_relations`. Tutte le query/CRUD dei plugin (`Record\Read`/`Persist`/`Edit`, `controllers/Record.php`, `JsonFilter::buildPluginSubquery`/`buildNestedCondition`) usano ora il solo `id_link`; `Alter::createMinimalTable()` non crea più la colonna per le nuove tabelle plugin; `Config::add_new_tb()`/`activateRadiocarbon()` non la registrano più in config. Nuova migrazione `M038_DropTableLinkFromPlugins`: droppa la colonna fisica e la relativa riga `bdus_cfg_fields` da ogni tabella `is_plugin=1` esistente (`bdus_geodata` esplicitamente esclusa: resta multi-tenant per costruzione, condivisa da tutte le tabelle geo-abilitate dell'app). Rimosso anche `lib/SQL/QueryObject.php`/`Validator.php`: codice morto (zero chiamanti in tutto il repo) che era l'unico punto a mescolare la logica di join di plugin e geodata. Copertura: nuovo `M038MigrationTest`, test esistenti aggiornati (`JsonFilterBacklinkTest`, `JsonFilterLookupTest`, `RadiocarbonCtrlTest`, `RecordPersistTest`, `RecordCtrlSaveEraseTest`, `AlterFkIndexTest`, fixture in `BdusTestCase`).

### Fixed

- **Controlli di privilegio (UAC) mancanti in tre controller** — `Debug::getLogs()`/`purgeLogs()`, `Vocabularies::list()`/`add()`/`edit()`/`erase()`/`sort()` e i quattro metodi di lettura di `AssemblageAnalysis` non applicavano nessun controllo `Authorization::can()`: qualunque utente autenticato via JWT poteva leggere/svuotare il log di sistema, modificare i vocabolari, o interrogare l'elenco tabelle/metadati/pivot di Assemblage Analysis, a prescindere dal proprio livello di privilegio. Aggiunto `admin` sul log applicazione; `read` sulla lettura dei vocabolari (`admin` sulle mutazioni — non basta più essere `writer`); `read` sui quattro metodi di lettura di Assemblage Analysis. Copertura: nuovi test di privilegio in `DebugCtrlTest`, `VocabulariesCtrlTest`, nuovo `AssemblageAnalysisCtrlTest`.

- **`self_writer` non poteva mai salvare, modificare o cancellare un proprio record** — `Record::saveRecord()` chiamava sempre `Authorization::can('edit')` senza passare il creator del record, quindi il ramo che permette a `self_writer` (25) di modificare solo i record che ha creato non scattava mai, nonostante `getRecords()`/`getRecord()` riportassero `can_add`/`can_edit: true` per lui. `saveRecord()` ora distingue creazione (`add_new`, include `self_writer`) da modifica (`edit` con il creator del record esistente, caricato una sola volta e riusato). `erase()` applica lo stesso trattamento, incluso per la cancellazione bulk — ogni id del batch viene valutato singolarmente, quindi un batch misto di record propri e altrui cancella solo i propri, riusando la risposta parziale già esistente (`partially_deleted_with_count`); chi non ha alcuna chance (privilegio peggiore di `self_writer`) riceve subito `not_enough_privilege` senza letture inutili. `getRecord()`: `can_edit`/`can_delete` ora riflettono la stessa logica creator-aware, così la UI non promette più un'azione che poi fallisce lato server. Copertura: nuovi test in `RecordCtrlSaveEraseTest` e `RecordCtrlGetRecordTest`.

- **`lib/Bdus/Router.php` (mappa privilegi per l'autenticazione via API key) disallineato dal comportamento reale dei controller** — per gli utenti JWT il gate reale è sempre il controller, ma per le API key `Router::ROUTE_PRIVILEGE` è l'unica applicazione effettiva. Trovate due divergenze: `SearchReplace::*` documentato `super_admin` ma applicato `admin` dal controller (mantenuto `admin`, allineata la mappa); `Vocabularies::add/sort/edit/erase` documentati `edit` (soglia `writer`, ≤20) ma ora applicati `admin` dal controller (allineata la mappa, vedi fix sopra). Senza questo allineamento una API key con privilegio `writer` avrebbe avuto un accesso diverso da un utente JWT con lo stesso privilegio, per le stesse identiche azioni.

- **Sezione "Plugin" (toggle generico) in Config → Tabelle era UI morta e mostrava tabelle plugin altrui** — la lista `available_plugins` restituita da `getTableConfig()` elenca tutte le tabelle `is_plugin=1` dell'app senza filtrare per `plugin_of`, quindi ogni tabella plugin auto-generata da un'altra tabella (es. `misure_radiocarbon`, creata attivando la datazione al radiocarbonio su "Misure") compariva anche nella sezione "Plugin" di tabelle non correlate (es. "Complessi"), con toggle apparentemente funzionante. In realtà quel toggle non ha mai avuto alcun effetto persistente per nessun tipo di plugin: `LoadFromDB::tables()` ricalcola sempre `plugin[]` da `is_plugin`+`plugin_of` a ogni caricamento della config, sovrascrivendo silenziosamente qualunque valore salvato tramite il toggle. Rimossa l'intera sezione lato frontend (`ConfigTableForm.vue`) insieme al codice morto associato (`availablePlugins`, `pluginOptions`, `togglePlugin`, chiave `plugin` nel payload di salvataggio) — i plugin restano gestibili solo dalla sezione "Plugin di sistema", l'unica con effetto reale.
- **`DeletedRecordsView`: il selettore tabella non permetteva mai di scegliere una tabella** — `tableOptions` mappava `tb.id` (campo inesistente sugli oggetti tabella restituiti da `/api/tables`, che espongono solo `name`) come `value` di ogni opzione della select; con `value: undefined` su tutte le opzioni, selezionarne una non aveva alcun effetto e la vista restava sempre sul placeholder "Select a table...". Allineato al pattern già corretto di `ImportView.vue`/`SearchReplaceView.vue` (`value: tb.name`).
- **Diff versioni (drawer "Version history"): placeholder `%d` non interpolati nel conteggio righe delle tabelle plugin collegate** — le stringhe i18n `version_plugin_snap_rows`/`version_plugin_cur_rows` usavano `%d`, ma `useI18n().t()` interpola solo `%s` (unica convenzione in uso in tutta la codebase, coerente con `tr::get` lato PHP) — il placeholder restava letterale e veniva mostrato in maiuscolo (`text-transform: uppercase` sulla label di sezione), es. `M_REPERTI_IN_US (%D ROW(S) IN SNAPSHOT → %D ROW(S) CURRENT)` invece del conteggio reale.
- **Record `us` importati via CSV nel dataset demo permanentemente non modificabili** — il campo `sigla` ha una regex di validazione dimostrativa (`^[A-Z]{1,3}\d{3,}$`), enforced sia client sia server-side su ogni salvataggio; i 15 record demo importati con sigla "EXT-US001".."EXT-US015" (creati via `/api/import/data`, endpoint che non applica questa validazione) la violavano e diventavano quindi non più salvabili via UI. Rinominati in "EXT001".."EXT015" nel fixture di seed, formato che rispetta la regex mantenendo il prefisso "EXT" come segnale di provenienza esterna.

## [5.3.0] - 2026-07-15

### Added

- **Plugin di datazione al radiocarbonio (C14)** — nuovo plugin di sistema attivabile per tabella da Config → Tables, sul modello dei plugin già esistenti (fuzzy-date, osteologia) ma con una differenza architetturale: a differenza di quelli, crea una vera tabella plugin figlia (`{tb}_radiocarbon`, collegata via `table_link`/`id_link`) invece di aggiungere colonne alla tabella principale — permette più datazioni per record e mantiene i campi calibrati come colonne indicizzabili/interrogabili via ricerca avanzata (niente colonna JSON). Calcolo di calibrazione (curva IntCal20 ufficiale, Reimer et al. 2020, bundle statico in `lib/Radiocarbon/data/intcal20.php`) sempre server-side al salvataggio — i valori calibrati eventualmente inviati dal client vengono ignorati e ricalcolati (`Record::saveRecord()`), mai attendibili come input. Restituisce il range "bounding" (min/max) a 1σ (68.2%) e 2σ (95.4%), non le vere regioni HPD disgiunte di OxCal — limite documentato sia in UI (tooltip sui campi calibrati) sia nella pagina docs dedicata. Copertura: 10 unit test sull'algoritmo di calibrazione (`RadiocarbonCalibratorTest`), 7 integration test su attivazione/salvataggio (`RadiocarbonCtrlTest`), fase hurl dedicata (39).
- **Dataset demo arricchito** (`19_seed_demo.hurl`) — aggiunte 3 datazioni al radiocarbonio, immagini allegate a reperti/sepolture/siti, un'analisi di assemblaggio di esempio (conteggio reperti per US e categoria), una ricerca salvata condivisa, un template di stampa per Unità stratigrafiche, un secondo utente demo con privilegio ridotto per-tabella, un messaggio di benvenuto homepage personalizzato, un record eliminato (per popolare la vista "Deleted records"), e una libreria Zotero di gruppo pubblica con due citazioni reali agganciate a record di esempio.
- **Favicon per bdus-app** — l'app non ne aveva nessuna (tab del browser vuota). Aggiunti `public/favicon.svg` (copiato da `bdus.svg`, già usato nel logo della schermata di login) e `public/favicon.ico` come fallback per i browser senza supporto SVG, entrambi ripresi da `bdus-docs`; collegati in `index.html` con `<link rel="icon" type="image/svg+xml">` + `<link rel="alternate icon">`.

### Changed

- **UX del modulo bibliografia Zotero (RecordView, modalità modifica) ridisegnata come modal** — il pannello di aggiunta era inline in fondo alla sezione: il campo di ricerca compariva sotto il selettore di libreria invece che affiancato, si perdeva a fine pagina, e i risultati (in un semplice `div` senza overlay proprio) potevano finire fuori dallo schermo scorrendo. `ZoteroSection.vue` ora apre un `Dialog` PrimeVue centrato: selettore libreria e campo di ricerca affiancati, stato di ricerca esplicito (icona a spinner nel campo + testo "Ricerca in Zotero…"), risultati sempre in un'area con altezza massima (`45vh`) e scroll proprio, mai fuori viewport. Ogni risultato ha ora un pulsante "+" dedicato invece di avere l'intera riga cliccabile (evita aggiunte accidentali scorrendo la lista), e il modal si chiude automaticamente dopo un'aggiunta riuscita invece di restare aperto. Corretto anche un overflow orizzontale nella lista risultati causato da URL lunghi non spezzabili nelle citazioni CSL restituite da Zotero (`overflow-wrap: break-word`).

### Fixed

- **Asse cronologico del grafo Harris Matrix (vista "Chronological") non seguiva pan/zoom** — `RsGraphChrono.vue` disegnava le tacche degli anni in un `<svg>` separato dal canvas Cytoscape, calcolate una sola volta in coordinate di modello; zoomando o trascinando il grafo i nodi si spostavano ma l'asse restava fermo. Un listener su `cy.on('pan zoom')` ora mantiene l'asse sincronizzato con la trasformazione live del grafo, usando la stessa formula di Cytoscape (`screenY = pan.y + modelY * zoom`).
- **Padding insufficiente in fondo alle sezioni del record e alla pagina di lettura/modifica** — `.record-section` (stile condiviso da tutti i fieldset di `RecordView`) aveva `padding-bottom: 0.75rem`, che faceva sembrare il contenuto "a filo" col bordo inferiore; portato a `1.5rem`. Aumentato anche il padding-bottom del contenitore di scroll `.record-content` (`1rem` → `2rem`) perché l'ultima sezione della pagina non risultasse incollata al bordo del viewport.
- **Warning Vue in console per il tipo della prop `id` di `ChronoDensityPanel`** — la prop era dichiarata `Number` ma `RecordView.vue` le passa `route.params.id`, sempre una stringa in Vue Router; il tipo è stato rilassato a `[Number, String]`, coerente con lo stesso pattern già usato dalle altre sezioni del record (`ZoteroSection`, `ManualLinksSection`, ecc.) per gli id passati da route.

## [5.2.0] - 2026-07-14

### Changed

- **Migrazione runtime da PHP 8.2 a PHP 8.4** — `Dockerfile` (`php:8.2-apache` → `php:8.4-apache`), `composer.json` (`require.php`, `config.platform.php`) e documentazione (README, docs.bdus.cloud) aggiornati. Sbloccata dalla rimozione di `funiq/geophp` nella stessa sessione (nessuna sua release taggata dichiarava compatibilità oltre PHP 8.2). `composer.lock` rigenerato dentro un container `php:8.4-apache` reale: nessun conflitto, `symfony/process` risolve naturalmente in `v8.0.13` (richiede PHP ≥8.4) ora che la piattaforma dichiarata corrisponde a quella reale. Build Docker pulita verificata da zero (estensioni `pdo_sqlite`/`pdo_pgsql`/`pdo_mysql`/`mbstring`/`gd`/`zip` compilano senza modifiche), container avviato senza crash loop, suite `--all-engines --setup --tests --unit` verde su SQLite/PostgreSQL/MariaDB. PHP 8.2 è in security-only da dicembre 2024 ed esce di EOL il 31/12/2026; PHP 8.4 è supportato fino al 2028.
- **Rimossa la dipendenza `funiq/geophp`, sostituita da un converter nativo** — la libreria era usata in soli 4 punti (`lib/Record/Read.php`, `controllers/Geoface.php` ×3, `controllers/Import.php`), esclusivamente per conversione di formato WKT↔GeoJSON (`geoPHP::load(...)->out(...)`), mai per operazioni geometriche (buffer, area, intersezioni, SRID). Nuova classe `Geo\WktGeoJson` (`lib/Geo/WktGeoJson.php`), due metodi statici `toWkt(array): string` / `toGeoJson(string): array`, supporta Point/LineString/Polygon/MultiPoint/MultiLineString/MultiPolygon (inclusi poligoni con hole); `GeometryCollection` non supportato (mai usato). 17 nuovi unit test (`tests/Unit/WktGeoJsonTest.php`) coprono il round-trip WKT→GeoJSON→WKT e GeoJSON→WKT→GeoJSON su tutti e 6 i tipi, oltre ai casi di errore. `composer.lock` rigenerato dentro un container `php:8.2-apache` reale; sblocca la migrazione a PHP 8.4 (nessuna release taggata di `funiq/geophp` dichiara compatibilità oltre PHP 8.2).
- **Backup/restore ora girano dentro l'immagine `bdus-api`, non più in un container `alpine` sibling** — `docker-backup.sh`/`docker-restore.sh` sono ora inclusi nell'immagine (`/usr/local/bin/`), invocati via `docker run --entrypoint` contro il volume `projects_data`. Eliminano il riconoscimento manuale del nome del volume dentro un container generico e, soprattutto, non richiedono più il pull di un'immagine `alpine` separata: bastano l'immagine `bdus-api` (che un deployment GHCR-only ha già) e il volume, funziona anche a stack fermo. Gli script `backup.sh`/`restore.sh` alla radice del monorepo restano l'interfaccia utente invariata (stessi argomenti, stessi nomi di archivio, stesso prompt di conferma) ma delegano l'estrazione/scrittura effettiva ai nuovi script nell'immagine; l'immagine di riferimento è configurabile con `BDUS_API_IMAGE` (default `ghcr.io/lad-sapienza/bdus-api:latest`).
- **bdus-app: 4 major npm aggiornati, precedentemente rimandati** — `pinia 2→4` (adottata direttamente la 4.0.0, uscita durante la sessione stessa, non la 3.0.4 originariamente pianificata; richiede `@vue/devtools-api ^8.1.5` come nuova dipendenza diretta), `cytoscape-dagre 3→4` (solo migrazione CJS→ESM/Rollup a monte, zero cambi all'algoritmo dagre), `vue-router 4→5` (nessun breaking change per chi non usa `unplugin-vue-router`; migrato il guard `onBeforeRouteLeave` di `RecordView.vue` dallo stile callback deprecato `next()` allo stile return/Promise; aggiunto un `overrides` in `package.json` per i nuovi peer opzionali `pinia`/`vite` non allineati), `vite 6→8` + `@vitejs/plugin-vue 5→6` insieme (accoppiati da peer-dependency; build ora su Rolldown/Oxc, ~5 volte più veloce). Tutti verificati con smoke test manuale completo in browser (login, record edit, Harris Matrix, ricerca, config) e build Docker di produzione pulita; nessuna breaking change visibile lato utente finale.
- **GitHub Actions bump a versioni native Node 24** — `actions/checkout@v4→v5`, `docker/metadata-action@v5→v6`, `docker/setup-qemu-action@v3→v4`, `docker/setup-buildx-action@v3→v4`, `docker/login-action@v3→v4`, `docker/build-push-action@v6→v7` in `docker-publish.yml` (bdus-api e bdus-app), elimina il warning di deprecazione "Node.js 20 is deprecated". Aggiunto anche `workflow_dispatch:` al trigger per poter testare il workflow a mano senza dover taggare una release.
- **Aggiornamenti di routine (minor/patch)** — bdus-api: `firebase/php-jwt 7.0.5→7.1.0`, `nikic/fast-route 1.3.0→1.3.1`, `phpunit/phpunit 11.5.55→11.5.56` (dev). bdus-app: `cytoscape 3.33.3→3.34.0`, `marked 18.0.3→18.0.6`, `vue 3.5.34→3.5.39`, `vue-chartjs 5.3.3→5.3.4`. Tutti entro i range già dichiarati.
- **Node runtime nello stage di build di bdus-app: `node:22-alpine` → `node:24-alpine`** — Node 24 è ora la versione LTS attiva (coerente con GitHub Actions, che già gira su runner Node 24), Node 22 è in maintenance-only. Riguarda solo lo stage di build dell'immagine Docker (Vite/npm), non il runtime servito (Nginx statico) né alcun ambiente di produzione già distribuito.

### Fixed

- **`funiq/geophp`/`symfony/process` fissati alla piattaforma PHP dichiarata, rimosso lo stopgap `--ignore-platform-req=php`** — il flag aggiunto in 5.1.1 mascherava il problema reale invece di risolverlo. `funiq/geophp` era lockato su `dev-master` (HEAD dichiara `php: 5.5 - 8.0`) mentre esiste una release taggata `v2.0.3` che dichiara `php: 5.5 - 8.2`, compatibile con la piattaforma corrente; `composer.json` ora fissa `"funiq/geophp": "^2.0.3"`. `symfony/process`, trascinato da `spatie/db-dumper ^3.0`, era risolto in `v8.0.11` (richiede PHP ≥8.4) nonostante `config.platform.php: 8.2` in `composer.json` — `composer.lock` è stato rigenerato per davvero dentro un container `php:8.2-apache` reale (non sulla macchina locale, che non ha PHP/Composer) e ora risolve `symfony/process` in `7.4.13`. `composer install` funziona di nuovo senza bypassare la validazione di piattaforma; `--ignore-platform-req=php` è stato rimosso da `docker-entrypoint.sh`.
- **Vulnerabilità di sicurezza in `guzzlehttp/guzzle`/`guzzlehttp/psr7`** (trascinati da `league/oauth2-google`) — `composer audit`, eseguito durante la rigenerazione del lock file di cui sopra, ha segnalato 3 advisory di severità media: dot-only cookie domain matching e silent HTTPS→cleartext downgrade in guzzle (< 7.12.1), CRLF injection nella serializzazione HTTP start-line in psr7 (< 2.12.1). Aggiornati a `guzzlehttp/guzzle 7.14.1` e `guzzlehttp/psr7 2.12.5`; `composer audit` ora non segnala nulla.
- **Vulnerabilità di sicurezza in `vite`** (bdus-app) — `vite <=6.4.2` era vulnerabile a NTLMv2 hash disclosure via UNC path handling e a un bypass di `server.fs.deny` su Windows (severità alta). Bump a `6.4.3`, entro il range `^6.0.0` già dichiarato; `npm audit` ora non segnala nulla.

### Known issues

- **`bdus-docs`: vulnerabilità in `esbuild` bundlato da `vitepress`** — `npm audit` segnala 3 advisory (1 alta, 2 moderate) per una CORS misconfiguration nel dev server di `esbuild` (GHSA-67mh-4wv8-2f99), trascinata transitivamente da `vitepress@1.6.4` (ultima release disponibile) tramite `vite`. Nessun fix disponibile a monte (`npm audit fix --force` non risolve). Rischio basso: interessa solo `vitepress dev` in locale (un sito malevolo visitato mentre il dev server gira potrebbe leggerne le risposte), non la build statica pubblicata in produzione. Da ricontrollare quando `vitepress` rilascerà una versione con `esbuild` aggiornato.

## [5.1.1] - 2026-07-13

### Fixed

- **Container API in crash loop su ogni deploy fresco** — `vendor/` è gitignored e mai incluso nell'immagine Docker; ogni container nuovo lo installa al primo avvio (`docker-entrypoint.sh`). `composer.lock` bloccava però `funiq/geophp` (`dev-master`, dichiara `php: 5.5 - 8.0`) e, tramite `spatie/db-dumper`, `symfony/process v8.0.11` (dichiara `php: >=8.4`) — entrambi incompatibili con la piattaforma dichiarata PHP 8.2, pur non essendoci reale incompatibilità di codice. `composer install` falliva ad ogni avvio → crash loop su qualunque installazione senza un `vendor/` persistito da prima. Fix: `docker-entrypoint.sh` passa `--ignore-platform-req=php` a `composer install`, che salta il controllo sulla versione PHP dichiarata dai singoli pacchetti mantenendo tutti gli altri controlli di piattaforma (estensioni, ecc.). Interessava **ogni immagine `bdus-api` pubblicata finora**, incluse quelle GHCR da `bradypus.yml`.

## [5.1.0] - 2026-07-13

### Changed

- **Script di backup/restore/seed per il volume `projects_data`** (`backup.sh`, `restore.sh`, `seed-demo.sh` — root monorepo) — `backup.sh`/`restore.sh` incapsulano i comandi `docker run ... tar` per backup/restore completo o per singola app (auto-rilevano il volume, `restore.sh` chiede conferma prima di sovrascrivere); `seed-demo.sh` è un wrapper sottile su `bdus-api/test.sh --no-docker --setup --seed` per popolare rapidamente un'istanza, anche remota, col dataset demo completo senza duplicare l'infrastruttura hurl.
- **README consolidati verso docs.bdus.cloud** — i tre README (BraDypUS, bdus-api, bdus-app) descrivevano ancora immagini "Docker Hub — coming soon" mai pubblicate (il deploy reale usa GHCR da `bradypus.yml`) ed erano andati fuori sync anche su altri fronti: `bdus-api/README.md` documentava un flag `--skip-unit` e una suite di 18 fasi hurl mai esistiti/non più veri (`test.sh` ne ha 38), `dev/architecture.md` descriveva una cartella `cfg/` con YAML per app rimossa da tempo (la config tabelle/campi vive nel DB). I tre README sono stati ridotti a quickstart + link; i contenuti corretti vivono ora solo in docs.bdus.cloud (`dev/testing`, `dev/architecture`, `guide/deploy`).

- **Plugin osteologico — i18n completo e vista tabella** — tutte le label del plugin (nomi ossa, categorie, opzioni dropdown conservazione/certezza) ora usano chiavi i18n invece di testo italiano hardcoded; `bonesConfig.js` usa `labelKey` al posto di `label`. Aggiunta vista tabella alternativa all'SVG nell'editor: toggle `[SVG] [Tabella]` permette di compilare presenza, conservazione, certezza e note per tutte le ossa in una griglia compatta per categoria, senza dover cliccare sull'SVG. La vista tabella (`OsteologyTable.vue`) è affiancata alla vista SVG esistente; entrambe scrivono sullo stesso modello dati. Aggiunte ~55 nuove chiavi i18n in `it.json` e `en.json`.

- **Plugin osteologico — ID anatomici standardizzati in inglese** — il modello dati del JSON `osteo_data` usa ora ID anatomici inglesi standard invece di nomi italiani: chiavi delle ossa (`cranium` anziché `cranio`, `femur_right` anziché `femore_dx`, ecc.), categorie corporee (`head`, `spine`, `thorax`, `shoulder`, `upper_limb`, `pelvis`, `lower_limb`, `foot`), suffissi lateralità (`_right`/`_left` anziché `_dx`/`_sx`) e valori degli attributi (`complete`/`fragmentary`/`traces` per conservazione; `certain`/`probable`/`uncertain` per certezza). Le label visualizzate agli utenti rimangono in italiano. I dati esistenti nel seed demo sono stati aggiornati di conseguenza.
- **DBML: fix test fase 36** — corretto il test `36c` che usava `{{app_name}}_us` (nome prefissato) invece di `us` (nome breve, coerente col config); corretti `36g`/`36j` che si aspettavano `parameter_missing` invece del codice effettivo `dbml_empty`; rimosso il pre-flight check ridondante in `dbml_apply()` che impediva l'apply parziale (tabelle con errori vengono già saltate da `DbmlImporter::apply()`).

### Added

- **Plugin osteologico (inventario ossa)** — nuovo plugin di sistema attivabile per tabella tramite **Config → Tabelle → Inventario osteologico**. Aggiunge una colonna `osteo_data TEXT` (JSON) al record e un pannello interattivo in RecordView:
  - **51 elementi anatomici** in 9 regioni corporee (testa, colonna, torace, spalla, arto superiore, pelvi, arto inferiore, piede, denti).
  - **Multi-individuo** — tab per individuo con label e note; il pulsante "Aggiungi individuo" aggiunge un nuovo scheletro vuoto.
  - **SVG interattivo** — visualizzatore skeleton zoomabile (rotella mouse o pulsanti +/−) e pannable (click+drag). Tooltip on hover. Legenda colori in fondo.
  - **BonePanel laterale** — in edit mode, click su un osso apre un pannello con quattro attributi: presenza (sì/no/non documentato), conservazione (completo / >50% / <50% / frammentario / tracce), certezza anatomica (certa/probabile/incerta), certezza lateralità (solo ossa pari).
  - **Disattivazione non distruttiva** — il toggle off rimuove il pannello ma preserva la colonna `osteo_data` e i dati già inseriti.
  - **Demo seed** — tabella `sepolture` nel seed demo con 3 sepolture di esempio (SEP001–SEP003, mono- e bi-individuale).
  - **Test** — 7 test PHPUnit in `ConfigCtrlTest` + fase hurl `38_osteology.hurl`.
  - File: `bonesConfig.js`, `BonePanel.vue`, `OsteologySvg.vue`, `OsteologySection.vue`; endpoint `POST/DELETE /api/config/table/{tb}/osteology`.

- **Tipo di campo `md` (Markdown)** — nuovo tipo di campo `"md"` che memorizza testo Markdown e lo rende in HTML nel modo visualizzazione. In modalità modifica compare una textarea con un pulsante toggle "Anteprima" / "Modifica" per vedere il rendering in tempo reale. La libreria `marked` (già presente come dipendenza) è usata per il parsing.
  - `controllers/fld_structure.json` — aggiunto `"md"` alla lista dei tipi disponibili, tra `"long_text"` e `"select"`.
  - `FieldDisplay.vue` — ramo `v-else-if="schema.type === 'md'"` con `v-html="marked.parse()"` e stili prosa (`.field-md`).
  - `FieldEditor.vue` — ramo `v-else-if="schema.type === 'md'"` con Textarea + toggle preview (`.md-editor-wrap`, `.md-preview`); ref locale `mdPreview` indipendente per ogni istanza del campo.
  - `it.json` + `en.json` — nuova chiave `preview`.

- **Sezioni accordion nel template system** — nuovo tipo di sezione `"type": "accordion"` nel JSON dei template. In questo tipo `content` è un array di pannelli `{ label, open, fields[] }` invece dei soliti `{ field, width }`. Ogni pannello è collassabile indipendentemente; `open: true` (default) lo rende aperto al caricamento.
  - `lib/Template/Loader.php::validate()` — aggiunto ramo `$isAccordion`: valida i campi dentro `panel.fields` con gli stessi controlli (unknown_field, invalid_width) usati per le sezioni core; salta il check di `width` sull'array `content` (che ora contiene pannelli, non field items).
  - `TemplateSection.vue` — ramo `v-if="isAccordion"` che rende `accordion-panels` con stato `openPanels[]` inizializzato da `panel.open`; click sull'header togola il pannello.
  - `TemplatesView.vue` — sostituisce il plugin Select con un selector "Tipo sezione" (core / plugin / accordion); quando il tipo è accordion mostra un editor per pannelli annidati (label, open-by-default, lista campi). `onSectionTypeChange()` resetta `content` e imposta/rimuove `type` e `plugin` in modo consistente. `saveTemplate()` pulisce `type` se diverso da `"accordion"`.
  - `it.json` + `en.json` — 4 nuove chiavi: `add_panel`, `open_by_default`, `panel_label`, `section_type`.

- **Scorciatoia da tastiera CMD+S / CTRL+S (`RecordView.vue`)** — un listener `keydown` su `window` (montato/smontato con il componente) intercetta `metaKey+s` (macOS) e `ctrlKey+s` (Windows/Linux) solo quando `mode === 'edit'`; chiama `saveRecord(keepEditMode = true)`, che salta il passaggio a `mode = 'read'` dopo il salvataggio e ri-popola `editData` tramite `enterEditMode()` dopo il ricaricamento del record. Per i record nuovi, un flag `pendingEditMode` fa sì che `fetchRecord()` ri-entri in modalità modifica dopo la navigazione verso il nuovo URL.

- **DBML import / export** — il pannello Config espone una nuova sezione DBML che permette di esportare l'intera configurazione dell'app (tabelle, campi, vocabolari) in un singolo file `.dbml` annotato e di importare nuove tabelle da un file DBML:
  - **Export** (`GET /api/config/dbml`) — serializza cfg + `bdus_vocabularies` in DBML valido per dbdiagram.io; le tabelle di sistema (`bdus_*`) sono escluse automaticamente; i valori degli Enum sono sempre quotati per compatibilità con spazi e trattini.
  - **Preview** (`POST /api/config/dbml/preview`) — valida il DBML senza scrivere nulla: errori bloccanti (`table_already_exists`, `pk_must_be_id`) e avvisi non bloccanti (`auto_add_id`, `auto_add_creator`).
  - **Apply** (`POST /api/config/dbml/apply`) — crea le tabelle nel DB e scrive la configurazione; tabelle con errori vengono saltate; i vocabolari dagli Enum marcati `// bdus:vocabulary` vengono inseriti in `bdus_vocabularies`.
  - Tre nuove classi: `Bdus\DbmlParser` (parser custom, no dipendenze esterne), `Bdus\DbmlImporter`, `Bdus\DbmlExporter`.
  - 41 nuovi test (15 unit DbmlParser, 12 unit DbmlExporter, 14 integration DbmlImporter) + hurl phase 36.

- **Traversata dei campi lookup (`id_from_tb`) in `JsonFilter`** — i campi configurati con `id_from_tb` memorizzano l'id del record referenziato; un oggetto annidato sul campo viene ora risolto con una subquery sulla tabella referenziata:
  - `filter[parent_id][sigla][_eq]=T001` → `crud_test.parent_id IN (SELECT id FROM crud_test WHERE sigla = ?)`
  - Funziona anche dentro le subquery plugin/backlink: `filter[tags][cat_ref][name][_eq]=Ceramics`
  - Le condizioni annidate sono compilate da un `JsonFilter` ricorsivo sulla tabella referenziata: tutti gli operatori, i gruppi logici `_and`/`_or`, la validazione dei campi e ulteriori hop lookup funzionano in modo trasparente.
  - Le condizioni dirette sul campo (`filter[parent_id][_eq]=3`) restano confronti per id, invariate.
- **Metadati `ref_tb` / `ref_field` in `getAdvancedConfig`** — i campi lookup nella lista campi della ricerca avanzata dichiarano la tabella referenziata e il suo `id_field`; il frontend usa questi metadati per emettere la traversata annidata, allineando la ricerca ai valori suggeriti dall'autocomplete (che provengono dalla tabella referenziata).

- **Analisi Assemblaggio** (`AssemblageAnalysis`, M034) — nuovo controller per la creazione e consultazione di analisi pivot su assemblaggi di materiale; le analisi vengono salvate nel DB e possono essere condivise:
  - **9 endpoint REST**: `GET /api/assemblages` (lista), `POST /api/assemblages` (salva), `GET /api/assemblage/sources` (tabelle sorgente disponibili), `GET /api/assemblage/table-meta` (campi + FK per il path builder), `POST /api/assemblage/data` (esecuzione pivot), `POST /api/assemblage/{id}` (aggiorna), `POST /api/assemblage/{id}/share`, `POST /api/assemblage/{id}/unshare`, `DELETE /api/assemblage/{id}`.
  - **Migrazione M034** (`CreateAssemblageAnalyses`) — crea la tabella `bdus_assemblage_analyses` con wizard-config JSON, flag di condivisione, `created_by` e timestamp.
  - `getSources()` restituisce tabelle normali e plugin con `parent_tb`/`parent_label`; `getTableMeta()` espone campi e relazioni FK per costruire il percorso multi-hop; `getData()` computa la pivot con misura configurabile (count, sum, count_distinct) e filtri JSON.
  - `getData()` restituisce anche `group_labels` (mappa id→etichetta umana via preview field), `group_tb` e `group_field`; la Vue li usa per mostrare sull'asse verticale l'etichetta leggibile invece dell'id numerico e per linkare le schede.

- **Timeline cronologica comparata** (`GET /api/chrono/timeline`, `ChronoTimelineView.vue`) — vista full-page che sovrappone sullo stesso asse temporale tutti i record con dati `fuzzy_date` delle tabelle selezionate; ogni tabella è una riga, ogni record un segmento colorato per certezza; parametri `from`, `to` e `tb[]` per filtro temporale e per tabella; navigazione dalla barra degli strumenti della DataView tramite il pulsante calendario.

- **Distribuzione cronologica derivata** (`GET /api/chrono/related/{tb}/{id}`, `ChronoDensityPanel.vue`) — pannello nel corpo della scheda record che mostra, per ogni tabella relata tramite FK, un istogramma a 60 bin della densità cronologica dei record collegati; evidenzia l'intervallo di picco con etichette `from`/`to`; ogni barra è un link filtrato alla lista dei record.

- **Endpoint upgrade** (`Upgrade` controller) — tre endpoint per la gestione dell'aggiornamento schema:
  - `GET /api/upgrade/status` — stato corrente (`major` / `minor` / `null`) senza autenticazione JWT.
  - `POST /api/upgrade/major` — esegue le migrazioni major (v4→v5); autenticazione diretta superadmin.
  - `POST /api/upgrade/minor` — esegue le migrazioni minor pendenti; richiede JWT admin.

### Changed

- **Ricerca avanzata (`DataView.vue`)** — le righe su campi lookup generano il filtro annidato `{ campo: { ref_field: { _op: valore } } }`; prima il confronto avveniva direttamente sulla colonna (che contiene id), quindi cercare per valore suggerito non trovava mai nulla.
- **Topbar** — aggiunto il link "by LAD" accanto al nome BraDypUS (punta a `https://purl.org/lad`); il burger menu è nascosto sugli schermi ≥ 1024px, dove la sidebar è sempre visibile e il pulsante si limitava a oscurare lo schermo con l'overlay.

### Fixed

- **`Config::setMain()` eliminava `bdus_version` da `config.json`** — il metodo usava `array_intersect_key($main, ...)` con i dati del form (che non contengono `bdus_version`) invece di `$this->cfg['main']` (config caricata + merge con i dati del form). Ogni salvataggio di proprietà app riscriveva un `config.json` incompleto; alla richiesta successiva `isMajorUpgradeNeeded()` trovava la chiave assente e restituiva `true`, bloccando tutte le route autenticate con 503. Fix: aggiunta `bdus_version` a `BOOTSTRAP_KEYS` e corretto l'intersect a usare `$this->cfg['main']`.

- **`Dispatcher` rispondeva HTTP 503 per `major_upgrade_required`** — 503 ("Service Unavailable") segnala ai tool di monitoring che il server è irraggiungibile, mentre il server è perfettamente operativo; è il client che deve eseguire un upgrade. Sostituito con **HTTP 409 Conflict** (conflitto tra lo stato corrente dell'app e la richiesta). Il body `{"status":"error","code":"major_upgrade_required"}` è invariato; il client legge il body e reindirizza al flusso di upgrade.

- **Grafici salvati di altre tabelle** (`ChartPanel.vue`) — eseguire un grafico salvato su una tabella diversa da quella corrente falliva con `invalid_field`: la definizione veniva ricostruita dal builder con la tabella corrente. Ora i grafici di altre tabelle vengono eseguiti con la definizione salvata, contro la loro tabella; "Salva come" persiste la definizione realmente eseguita.

- **Badge "aggiornamento disponibile" persistente in pagina login** — `listApps()` confronta `bdus_version` in `config.json` con la versione da `composer.json`; `writeProjectVersion()` veniva chiamata solo tramite `Migrate::run()`, cioè solo nel flusso di upgrade. Un login su un'app già aggiornata non scriveva mai la versione corrente → la chiave risultava assente o obsoleta → il badge compariva sempre. Fix: `Login::auth()` chiama `Migrate::run()` anche quando non ci sono migrazioni pendenti (non-fatal try/catch); la chiamata è idempotente e costa solo 2 query + 1 file write per login.

- **Etichette gruppi nell'Analisi Assemblaggio sempre vuote (`—`)** (`AssemblageAnalysis::getData()`) — la JOIN per il label lookup usava `ON fkCol = _lbl.{id_field}` dove `id_field` è il campo semantico configurato (es. `'us'`), non la chiave numerica `id`; il confronto tra un intero FK e una stringa non trovava mai corrispondenza. Fix: il JOIN usa sempre `ON ... = _lbl.id` (chiave autoincrement).

- **Dialogo di conferma eliminazione in `AssemblagesView` mostrava la chiave i18n letterale** — la chiave `delete_confirm_message` mancava in entrambi i file locale (`it.json`, `en.json`). Aggiunta la traduzione italiana e inglese corrispondente.

- **Tooltip della Timeline cronologica completamente trasparente** (`ChronoTimelineView.vue`) — le variabili CSS PrimeVue `--p-surface-card` e `--p-surface-overlay` non sono definite su `:root` ma solo all'interno del sotto-albero del tema; gli elementi teletrasportati in `<body>` non le ereditano, risultando in `background: transparent`. Fix: sostituito con `rgba(255,255,255,0.92)` per il tema chiaro e `rgba(30,41,59,0.92)` per il tema scuro (classe `.dark-mode` su `<html>`).

### Removed

- **Connettore XOR** — rimosso da `getAdvancedConfig`: non era supportato da `JsonFilter` (il frontend lo trattava silenziosamente come AND) e non risulta usato in pratica.
- **Pulsanti parentesi nella ricerca avanzata** — erano UI senza effetto: `buildFilterFromRows` non li ha mai considerati (il raggruppamento segue la precedenza standard AND-su-OR).

## [5.0.3] - 2026-06-16

### Added

- **Pubblicazione immagini Docker su GitHub Container Registry (GHCR)** — nuovo workflow CI (`docker-publish.yml`) in bdus-api e bdus-app pubblica `ghcr.io/lad-sapienza/bdus-api` e `ghcr.io/lad-sapienza/bdus-app` ad ogni tag `v*` (build multi-piattaforma amd64/arm64, cache GHA).
- **`bradypus.yml`** (root monorepo, ex `docker-compose.hub.yml`) — compose file di produzione che usa le immagini GHCR anziché richiedere il sorgente; supporta `BDUS_VERSION` per il pinning della versione e `BDUS_PORT` per configurare la porta host del frontend (utile dietro reverse proxy).

## [5.0.2] - 2026-06-06

### Added

- **Filtro cross-table a 1 hop con FK esplicita (backlink)** — `JsonFilter` supporta ora due modalità di join cross-table:
  1. **Plugin** (`table_link` / `id_link`): comportamento invariato.
  2. **Backlink** (colonna FK esplicita): quando la tabella richiesta nel filtro non è un plugin della tabella principale ma compare nella sua configurazione `backlinks` nel formato `"refTb:viaTb:fkCol"`, viene generata la subquery corretta: `main.id IN (SELECT fkCol FROM viaTb WHERE …)`.
  - Esempio PAThs (Caso 1): `filter[m_msplaces][type][_eq]=discovery` → `places.id IN (SELECT place FROM m_msplaces WHERE type = ?)`

- **Filtro cross-table a 2 hop (backlink → plugin_of parent)** — all'interno di una condizione su una tabella via (plugin o backlink), se compare un'ulteriore chiave non-campo che corrisponde al `plugin_of` della tabella via, viene generata una subquery annidata:
  ```
  main.id IN (SELECT fkCol FROM viaTb WHERE table_link = ? AND id_link IN (SELECT id FROM parentTb WHERE …))
  ```
  - Esempio PAThs (Caso 2): `filter[m_msplaces][manuscripts][palimpsest][_eq]=1` → `places.id IN (SELECT place FROM m_msplaces WHERE table_link = 'manuscripts' AND id_link IN (SELECT id FROM manuscripts WHERE palimpsest = ?))`.
  - Limitazione: massimo 2 hop; catene di 3 o più livelli non sono supportate.

## [5.0.1] - 2026-06-06

### Fixed

- **`tb_stripped` rimosso dalla risposta API** — il campo ridondante è stato eliminato da `metadata`, dagli item di `manualLinks` e dalla risposta di `POST /api/manual-link`. Le variabili PHP associate rimosse di conseguenza.
- **`links` / `backlinks` / `manualLinks` serializzati come `{}` quando vuoti** — in PHP un array associativo vuoto veniva codificato come `[]`; il cast a oggetto ora avviene nel controller, prima di `returnJson`, senza interferire con `Edit.php` che usa queste strutture come array internamente.
- **`id_field` nullo in `getManualLinks()`** — quando la tabella linkata non ha `id_field` configurato, la query generava `SELECT  as label …` causando un errore SQL; aggiunto fallback a `'id'`.
- **OpenAPI `RecordResponse` riallineato alla risposta reale** — nomi corretti (`tb_id`, `rec_id`, `id_field`, `can_add`), tutti i campi top-level documentati (`backlinks`, `manualLinks`, `geodata`, `rs`, `bibliography`, `schema`), tipo di `links` corretto da `array` a `object`, `$ref: RecordFile` sostituito con il corretto `LinkedFileItem`.
- **`nullable: true` → sintassi OpenAPI 3.1** — 34 occorrenze di `type: X` + `nullable: true` convertite in `type: [X, 'null']`.

## [5.0.0] - 2026-06-06

Complete rewrite of the frontend, from jQuery + Bootstrap 3 + server-side Twig
to a **Vue 3 SPA** (Vite, PrimeVue Aura theme). The PHP backend is preserved and
extended with a clean REST API consumed by the new frontend.

---

### New features

#### Interface

- **New design system** — PrimeVue Aura theme with full dark-mode support and
  CSS custom-property tokens. Responsive layout with a collapsible sidebar
  (desktop) and a slide-in drawer (mobile).
- **Locale switcher** — toggle between 🇮🇹 Italian and 🇬🇧 English at any time;
  the entire UI is internationalised.
- **Per-app primary colour** — administrators can choose from 8 colour presets
  (Indigo, Blue, Violet, Emerald, Teal, Amber, Rose, Slate) in Config → App settings.
  The change takes effect immediately for all users.
- **App name in topbar** — the current application name is displayed next to
  "BraDypUS", making it easy to identify tabs when several apps are open simultaneously.

#### Authentication & security

- **Stateless JWT auth** — PHP sessions are gone. Each browser tab holds its own
  signed token (`sessionStorage`), so multiple applications can be open at the same
  time without interference. Tokens refresh silently when less than 30 minutes remain.
- **OAuth2 / SSO** — users can sign in with Google or ORCID without a local password.
  Providers are configured per-application; unconfigured providers are hidden.
- **API keys** — external integrations authenticate with per-application API keys
  carrying an explicit privilege level (read / edit / admin).
- **Per-table privilege overrides** — admins can grant per-table read/write/admin
  rights to individual users, with an optional SQL WHERE clause for row-level filtering.

#### Data management

- **DataView** — paginated record list with:
  - Fast search, advanced search, and SQL expert mode.
  - Active filter persisted in the URL — the Back button restores the exact search state.
  - Sortable, togglable columns with persistent column order per table.
  - Streaming export (CSV, XLSX, JSON) from any active search.
  - One-click Harris Matrix button for tables with stratigraphic relations.
- **RecordView** — unified view and edit mode:
  - Two-column sticky layout: main fields on the left; links, geodata, bibliography,
    chronology, and RS in a persistent right sidebar.
  - All field types: text, long text, date, boolean, select, combo_select,
    multi_select, slider, link_to, link_out.
  - Plugin tables with inline add / edit / delete rows.
  - Unsaved-changes guard on navigation — only fires when data was actually modified.
  - File gallery with drag & drop upload, sort, and delete.
  - Duplicate record — one click copies all core fields; `creator` is set to the
    current user.
  - Version history with per-field diff and one-click restore.
- **Typed manual links** — when linking two records, an optional free-text relation
  label can be attached (e.g. *cites*, *is part of*). Labels appear as chips in the
  Linked records section.
- **Manual links graph** — toggle between list and an interactive force-directed graph
  of all linked records; clicking a node navigates to that record.

#### Files

- **File management view** — dedicated page (sidebar: *File management*) listing all
  uploaded files in the application. For each file: thumbnail / icon preview,
  filename, inline-editable description and keywords, linked-record badges, orphan
  indicator. Filters: *Orphans only* (files not attached to any record).
  Per-file actions: replace the binary while keeping metadata, or delete.
- **Image auto-resize** — if `maxImageSize` is set in App settings, raster images are
  automatically downscaled on upload. Vector formats and documents are unaffected.

#### Fuzzy-date / Chronology plugin

- Activate per table via Config → Table settings → Chronology toggle.
  Five fields are created in the database (`chrono_from`, `chrono_to`,
  `chrono_label`, `chrono_certainty`, `chrono_period`) and a dedicated
  **ChronoSection** appears in the record's right sidebar.
- Input: free-form chronological range (e.g. `c1 BCE/c4 CE`, `-600/1800`).
  The parser resolves BCE/CE qualifiers, century notation, and fuzzy markers.
- Certainty levels: Certain / Probable / Uncertain — stored as an integer,
  displayed with colour coding.
- Deactivating the plugin removes the section from the UI; the database
  columns are preserved (data protection).

#### Stratigraphic relations (Harris Matrix)

- **Redesigned** — relations now store integer foreign keys (record primary keys)
  instead of free-text identifiers, enabling real referential integrity.
  Existing data is converted automatically at first login after upgrade.
- **Add relation** — AutoComplete search replaces the manual text input; users
  pick a record from the same search used for geodata and manual links.
- **Harris Matrix view** — full-page interactive Cytoscape.js / dagre graph at
  `/:app/matrix/:tb`. Stratigraphic cycles are highlighted in red; edge labels
  use the correct relation name. Available from the DataView toolbar.
- **Inline RS panel** in RecordView — shows direct relations with human-readable
  labels; navigates to any related record.

#### Configuration

- **Bookmarkable URLs** — every config panel has its own URL
  (`/:app/config/app`, `/table/:tb`, `/fields/:tb`, etc.); browser back/forward
  and deep links work.
- **Field form improvements**:
  - All parameter labels translated (no more raw JSON key names).
  - Boolean parameters (`readonly`, `hide`) rendered as toggles.
  - `vocabulary_set`, `get_values_from_tb`, and `id_from_tb` are hidden unless
    the field type is `select`, `combo_select`, or `multi_select`.
  - `get_values_from_tb` replaced by a two-level cascading UI: pick a table,
    then pick a field — no manual string formatting.
- **Table form improvements**:
  - Help text below every parameter.
  - `is_plugin` rendered as a toggle.
  - Preview fields replaced by a MultiSelect with chip display.
  - Plugin tables shown as a labelled list of toggles, matching the system
    plugins layout.
- **FK constraints and user indexes** — define foreign key constraints between
  tables and custom indexes directly from the Relations and Table panels.
  Orphan-check runs before applying a constraint; the relation is saved even
  if the constraint cannot be applied to the DB.
- **Upgrade assistant**:
  - *v4 → v5*: detected automatically on login; a dedicated screen guides the
    superadmin through the one-time migration without touching the normal auth flow.
  - *Minor upgrades (v5.x → v5.y)*: pending database migrations are shown to
    the admin in a post-login confirmation screen before entering the application.

#### Vocabularies

- **Filter** — type to narrow the vocabulary list on the left.
- **Field usage** — selecting a vocabulary shows which table/field combinations
  reference it, so unused vocabularies are easy to identify.

#### Other

- **Design Templates** — visual JSON editor for record-view layouts: create,
  edit, rename, and delete per-table templates with section cards and field rows.
- **Per-app widget system** — drop a native ES module in
  `projects/{app}/widgets/{name}.js` and attach it to a field via the `widget`
  config property; the widget mounts inside RecordView and receives the live
  field value.

---

### Changed (breaking)

- **Frontend technology stack**: jQuery + Bootstrap 3 + Twig replaced by Vue 3
  SPA. Custom jQuery plugins and any code that relied on server-rendered HTML are
  no longer present. All data is exchanged as JSON.
- **Authentication**: PHP sessions replaced by JWT Bearer tokens. Cookies are no
  longer used. Existing passwords are transparently upgraded from SHA-1 to bcrypt
  on first login.
- **Search API**: the `search_type=advanced` / ShortSQL DSL is retired.
  All structured search now uses the Directus-style `filter` format.
  Saved queries using the old format must be recreated.
- **Stratigraphic relations config**: `tables.{tb}.rs` changed from a field-name
  string (e.g. `"sigla"`) to a boolean flag (`1` / `true`). Updated automatically
  by migration M030 on first login after upgrade.
- **Table prefix system** (`APP__`): the application-name prefix on table names is
  removed. SQLite apps are migrated automatically at first login; no manual action
  required.
- **`creator` column** on user data tables: now nullable with a foreign key to
  `bdus_users (id) ON DELETE SET NULL`. Records whose creator was deleted are
  not affected; the `creator` field is simply set to `NULL`.
- **Field parameters removed**: `disabled` (absorbed by `readonly`),
  `force_default`, and `active_link` are no longer read from configs or offered
  in the UI. Existing YAML configs using `disabled: true` are silently treated as
  `readonly: true`; no migration required.
- **Plugin table naming**: the `m_` prefix convention is no longer required or
  enforced. Existing tables with the prefix continue to work unchanged.
- **Obsolete config fields removed**: `gmapskey`, `googleanaytics`,
  `virtual_keyboard`, `api_login_as_user`, `auth_login_as_user` are stripped from
  stored configs by the migration runner.

---

## [4.4.7] - 2026-05-09

### Fixed
- Re-enabled SQL query validation (`Validator`) which was permanently disabled by a `true === false` guard. Root cause (system tables and auto-joined aliased tables triggering false exceptions) is now fixed: the Validator skips tables not present in the user config instead of throwing.

## [4.4.6] - 2026-05-09

### Fixed
- Removed stale TODO comment in `geoface::saveNew()`: the referenced bug (`$new_id` undefined) had already been resolved; comment was misleading

## [4.4.5] - 2026-05-09

### Fixed
- Fixed inverted condition in `GetChart` that prevented any chart from being retrieved via the API
- Fixed wrong column reference in `GetChart` (`sql` → `sqltext`) that would have caused a DB error after the condition fix

## [4.4.4] - 2026-05-09

### Security
- Upgraded password hashing from SHA1 to bcrypt (`password_hash`/`password_verify`). Existing SHA1 hashes are transparently migrated to bcrypt on next successful login.

## [4.4.3] - 2024-02-06

### Fixed
- Fixed issue short_sql of links not formatting properly table name

## [4.4.2] - 2022-12-22

### Fixed
- Fixed issue with line-breaks being removed from template text upon update

## [4.4.1] - 2022-12-20

### Fixed
- Fixed issue with id_link type not being set correctly on new plugin table creation
- Fixed blocking issue that prevented new vocabularies to be added

## [4.4.0] - 2022-11-28

### Changed
- Updated copyright year

### Added
- Added the possibility to rotate images in the file galley view

## [4.3.2] - 2022-11-26

### Added
- Fast links to other records support now strings. Spaces must be replaced with `+`. Valid examples are: `@testtable.1`, `@testtable.my+id`, `@testtable.1[One]`, `@testtable.my+id[Some text]`

## [4.3.1] - 2022-11-26

### Fixed
- Fixed issue with vocabularies names not being pushed to popup when a new vocabulary item was created (issue #11).

## [4.3.0] - 2022-11-24

### Removed
- DARE basemap for GeoFace was removed as a default option. It can be added as a custom Web Tile Service.

### Added
- GeoFace can be configured to use custom WMS, WTS and locally stored csv, gpx, kml, wkt, topojson, and geojson files

## [4.2.5] - 2022-08-04

### Fixed
- Fixed bug menuValues not working with PostgreSQL

## [4.2.4] - 2022-02-18

### Fixed
- Fixed bug with chart edit module referring sql instead of sqltext

## [4.2.3] - 2022-02-18

### Changed
- Updated twig/twig from v3.3.2 to v3.3.8
- Updated intervention/image from v2.6.1 to v2.7.1
- Updated michelf/php-markdown from v1.9.0 to v1.9.1
- Updated monolog/monolog from v2.3.2 to v2.3.5

## [4.2.2] - 2022-02-18

### Fixed
- Updated README.md
