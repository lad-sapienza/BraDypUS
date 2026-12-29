---
title: Files as a first-class table (internals)
---

# Files as a first-class table: internals <Badge type="tip" text="v5.30.0" />

Why files work as they do. For use see the [files guide](/guide/usage/files); who may do what is in
[groups & permissions](./groups-permissions#files-auth-fileaccess); the code is in
[the library map](./lib-map) (`Auth\FileAccess`, `File\Send`, `Image\Presets`, `Auth\SessionCookie`).

## The problem it closed

Binaries used to be public: they lived at `projects/{app}/files/{id}.{ext}`, the web server served them
directly (`.htaccess` sent to PHP only what did not exist), ids were sequential, so no permission could
apply. Writes checked only "edit on some table", and the columns of `bdus_files` were hard-coded in
several places, so files had no custom fields. The change gives files back what bdus4 had: permissions
like any table and custom fields.

## Decisions

- **`id` stays an integer** (relations, versions, rules, links use it); a random v4 **`uuid`** is the
  public identifier and the name on disk. Replacing a binary keeps the `uuid`.
- **File ↔ record links stay N-N** in `bdus_file_links`.
- **Permissions: explicit rules on `bdus_files` *and* inheritance from linked records**; inherited write
  needs *all* linked records to be changeable. An orphan file is reached only by an explicit rule (nothing
  to inherit from, no right for its creator). Rules on all tables (`*`) and the global tiers include
  `bdus_files`. One class decides: `FileAccess::readCondition()` for lists and serving, `FileAccess::may()`
  for one file. **No other code decides file permissions.**
- **The original is never anonymous.** Anything that may leave the system without a login is a *preset*:
  each preset has an access (`public` or `inherit`) and an `enabled` switch; a file is shown through a
  public preset only when its `public` flag is set. A preset can be disabled, never deleted; a disabled
  preset is a 404 for everyone. `thumb` is built in, `inherit`, always listed and not disableable, because
  the table and card views use it. Files that could not be read get a 404, not a 403, so that their
  existence is not confirmed.
- **The browser loads images through a cookie** (`<img>` cannot send a header). It authenticates **only
  `GET`/`HEAD` on the file routes**; every other route keeps requiring `Authorization: Bearer`, which
  removes the CSRF surface of cookie auth by construction. API keys and MCP keep the header. The cookie
  follows `token_version` revocation. A cross-origin deployment is supported
  (`SameSite=None`, HTTPS only, set by itself when the application lists other origins; CORS with the application's explicit list of origins, never `*`).
- **Deleting a record asks about its files**: those linked only to it are listed (with a preview) and
  the user chooses, per file, to delete or keep them (an orphan). Without the `files` parameter the API
  keeps the files and reports the orphans created; this replaced the old silent purge.
- **Direct static access to `files/` is closed**, the breaking step, last in the sequence. Large
  downloads go through the chunked `File\Send` (a server-side handover such as `mod_xsendfile` was
  declined: Nginx buffers anyway, see [the image](./single-image)).

## The migration

Runs through the normal minor upgrade, idempotent and resumable: add `uuid` (backfilled, unique) and
`public`; rename `files/{id}.{ext}` to `files/{uuid}.{ext}` one file at a time (a missing file is logged
and skipped, never aborts; a journal allows a re-run); purge the derived cache (keyed by id).
**Today's behaviour is kept for public sites**: existing presets become `public` and existing files
`public = 1`, new uploads default to `public = 0`. `DB\Verify\MigrationVerifier` checks every row has a
`uuid`, every file exists under it and no old-style name is left, and reports old URLs
(`files/{id}.{ext}`) still written in text fields, templates and the welcome text. Make a backup first, as
for any production migration.

## Tests

`tests/Integration/FileAccessTest.php` is the matrix (explicit × inherited × orphan × locks × tiers ×
status). Every new guard has a test that fails when the guard is removed. The migration was rehearsed on
copies of real applications, on all three engines, with files on disk.
