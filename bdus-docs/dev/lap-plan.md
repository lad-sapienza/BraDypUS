# LAP plugin: plan

Import of [Laser Aided Profiler](https://www.laseraidedprofiler.com) (LAP) pottery drawings, stored by
the LAP in [Deposit](https://github.com/demjanp/deposit) databases. **Phase 1 (import and merge) is
implemented** ([user guide](/guide/system-plugins/lap)); SVG drawing, export back to the LAP and plates are later phases.

## Principles

- Only the JSON format is read. Pickle is never deserialised: it can execute code.
- No database is shared with the LAP: its relational PostgreSQL mode drops the whole schema on save.
- The complete original data of every drawing is kept, so that a later export loses nothing.
- Nothing of the LAP software is decompiled or copied. Behaviour is reconstructed from the exported
  data and from what the authors publish.
- The import is an API; the interface is one of its clients.

## Configuration

The plugin is activated on the table that holds the pottery (`POST /api/config/table/{tb}/lap`):

| Setting | Meaning | Default |
|---|---|---|
| `match_field` | field of `{tb}` compared with the LAP id | none, required |
| `photo_keyword` | keyword added to every imported photo in the files table | `lap` |
| `strip_suffix` | ignore a trailing `-D1`, `-D2`… (several drawings of one object) when matching | on |

Activation creates the plugin table `{tb}_lap`, one row per drawing attached to a record.

## Data

- `{tb}_lap`: searchable summary (LAP id, source, radius, diameter, rim / bottom / lid, EVE, LAP dates,
  software version). Geometry is not here: record history would copy it at every edit.
- `bdus_lap_drawings`: the original data of each drawing (compressed), attached or not to a record.
- Photos: files table, **never resized or converted** (mask, position and scale are in pixels), with the
  configured keyword, linked to the record when there is one.
- Other resources (the LAP's own reconstruction, RTI): `projects/{app}/lap/`, not in the files table.

## Identity and merge

- A drawing is identified by its creation timestamp (`Date_Created`), not by the LAP id: ids get renamed.
- Re-importing the same data changes nothing.
- An incoming drawing **older** (by `Date_Modified`) than the stored one never overwrites it.
- A database that lacks an image never removes an image already stored; an older database that has it
  fills it in. The result does not depend on the order of the imports.
- Two different drawings with the same LAP id are both kept and reported in the preview.
- A drawing with no matching record waits in `bdus_lap_drawings`; it can be attached later, or a record
  can be created for it.
- Empty drawings (no id and no profile) are skipped.
- An attached drawing moves only when it was attached by its id and a newer version has the id of
  another record. Suggestions for misspelt ids (separators, case, leading zeros) are never applied.

## Upload

Archives are larger than the usual upload limit, so they use the chunked upload of the imports
(`POST /api/upload`, `Upload\Temp`); `POST /api/lap/open` then takes the file and lists its databases.
The zip is untrusted: only
the chosen JSON and the resources it references are read, no entry is extracted by its path, sizes and
extensions are checked. `_backup/`, `_deleted/` and `_thumbnails/` are ignored. An upload with a single
database is removed once imported, any other after a day (at the next upload).

## Permissions

Importing is an administrator operation. Records are still written through `Record\Save`, in one
transaction, so locks and validation apply.

## Code

`lib/Lap/`: `Archive` (safe reading), `Deposit` (reads the graph), `Drawing` (identity,
comparison, merge, summary; no I/O), `Importer`, `Plugin` (activation, settings). Controller `Lap`.
The settings are the `lap` attribute of the parent table and include the name of the plugin table, which
does not change when the parent is renamed; `bdus_lap_drawings.table_name` follows the rename and is
cleared when the table is dropped.
