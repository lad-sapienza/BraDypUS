# LAP plugin: internals

Import of [Laser Aided Profiler](https://www.laseraidedprofiler.com) (LAP) pottery drawings, stored by
the LAP in [Deposit](https://github.com/demjanp/deposit) databases: import and merge, SVG drawings, sheets to
compose plates with (BraDypUS does not lay out plates) and export back to the LAP. For use see the
[user guide](/guide/system-plugins/lap); this page keeps the rules and the reasons.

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
| `suffix` | naming rule for several drawings of one object, `{n}` being the number (`Lap\Suffix`); removed when matching an id that is not itself a value, and used in captions | `-D{n}` |

Activation creates the plugin table `{tb}_lap`, one row per drawing attached to a record.

## Data

- `{tb}_lap`: searchable summary (LAP id, source, radius, diameter, rim / bottom / lid, EVE, LAP dates,
  software version). Geometry is not here: record history would copy it at every edit.
- `bdus_lap_drawings`: the original data of each drawing (compressed), attached or not to a record.
- Photos and other resources (the LAP's own reconstruction, RTI): `projects/{app}/lap/files/`, named
  by content hash, **never resized or converted** (mask, position and scale are in pixels). They are not
  in the files table: they are material to build a drawing, not documentation of the record.

## Identity and merge

- A drawing is identified by its creation timestamp (`Date_Created`), not by the LAP id: ids get renamed.
- Re-importing the same data changes nothing.
- An incoming drawing **older** (by `Date_Modified`) than the stored one never overwrites it.
- A database that lacks an image never removes an image already stored; an older database that has it
  fills it in. The result does not depend on the order of the imports.
- The sample's own resources (the reconstruction) are replaced by those of a newer version that
  brings them; the photos already stored are kept.
- Two different drawings with the same LAP id are both kept and reported in the preview, unless the
  table's `replace_by_id` setting is on (next section).
- A drawing with no matching record waits in `bdus_lap_drawings`; it can be attached later, or a record
  can be created for it.
- Empty drawings (no id and no profile) are skipped.
- An attached drawing moves only when it was attached by its id and a newer version has the id of
  another record. Suggestions for misspelt ids (separators, case, leading zeros) are never applied.

## Redraws

Off by default (`replace_by_id` in the `lap` attribute, no migration). When on, `Lap\Redraws::resolve()`
(pure) groups the drawings of a table by the exact LAP id (`trim` only: no case or separator tolerance,
so a wrong match never hides a drawing) and makes the latest creation date (the uid) current; the others
get `bdus_lap_drawings.superseded_by` (M068) set to its uid. Empty ids and hash uids (not a date) are
left out. The state is **computed again**, from the ids as they are now, by `Importer::sync()` at the end
of every import and attach, and by `Importer::refresh()` when the setting changes: order independent,
and correcting an id or switching off restores the drawing. Superseded drawings are never deleted and
keep `record_id`, but have **no row in the plugin table** (so nothing else treats them as current); a
restored one gets it back through `Record\Save`. `RecordDrawings::load()` skips them (captions follow
the current ones), `older()` returns them for the record page, the style page and the "with drawings"
filter skip them, and the exporter keeps all of them. Choices: automatic replacement because the old
version stays recoverable; exact comparison because a sigla reused for another piece would otherwise be
hidden; no restore button in v1 (correct the id in the LAP).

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

## Drawing

`Lap\Renderer` draws one stored drawing as SVG; it is meant to be the only renderer, used for the record,
the download and, later, plates. One unit is a millimetre of the object. `GET /api/lap/{tb}/record/{id}`
lists the drawings of a record, `GET /api/lap/{tb}/drawing/{drawing}` draws one; both ask for read access
to the record.

Stored and placed as they are: profile, details, inflection and break lines, measures, annotations and
photos (a pixel `p` goes to `c + R(Angle)·Scale·(p − c) + Position`, `c` centre of the mask's rectangle).

Not stored, **reconstructed by comparing exported data with the LAP's own SVG output** (no code of the
LAP was read; this is the list to show its authors):

| Element | Rule |
|---|---|
| Mirrored contour | outer way round the profile, from `Rim_Point` (or the top vertex nearest the radius) to `Bottom_Point` (or the lowest vertex); only with a radius. What has another part of it farther from the axis at the same height (the underside of an overhanging rim) is left out, except the end under a preserved or flat base |
| Axis | at x = 0 over the height of the profile; on a side not preserved (no rim, no bottom) a 3 mm mark, a gap and a 3 mm stroke |
| Rim line | with a rim: from the radius on one side to 5 mm short of it on the section side |
| Base line | with a bottom: across the axis at the lowest point |
| Diameter text | twice the radius, in cm, above the section side |
| Scale bar | bar of 10, 20, 50, 100… mm by width, segments of 1 cm (an approximation) |

On the data of the pilot project 97% of the straight and curved lines fall within 0.25 mm of the LAP's.
Known differences: rim and base line ends, label positions. `show_half_vessel` has no visible effect in
the exports examined and is ignored.

In the output a photo is cropped to the rectangle around its mask and painted white outside it
(`Lap\Cutout`, JPEG), unlike the LAP, which embeds the whole picture. Stored photos are never changed.

### Style

`Lap\Style` holds the graphic norms: for each kind of line whether it is drawn, width, colour, solid /
dashed / dotted; section fill; font; diameter text; scale bar and caption with their distances; side of
the section and photo in front or behind. Every length is **on paper** (the same at any scale), except
the length the scale bar measures. Unlike the LAP, the font size does not follow the width of the
drawing. `null` means as the drawing was saved. Data are not style: shape, preserved rim and bottom,
which lines are marked as dashed. Each kind of element is a layer (`<g>`) of the SVG.

The style is stored per table (`lap.style`, only the values that differ from the defaults) and edited
on its own page, with a preview. It holds also the caption template (`Lap\Caption`) and what goes into
the `<metadata>` of the SVG (Dublin Core in RDF, and names of our own). Endpoints
`/api/config/table/{tb}/lap/style` (read, save) and `…/preview`, super administrators.

Later: measures derived from the profile (preserved height, maximum and base diameter, wall
thickness; capacity only for complete profiles).

## Sheets

`GET /api/lap/{tb}/sheets` (`Lap\Sheets`, read access) writes a zip of SVG for composing plates: large
sheets with one group per drawing, one file per drawing, a CSV index. Records come from the same query
as the list, so row restrictions apply. Plate layout (packing, pagination) is left to other programs.

The page is what a sheet measures on paper, exactly: `format` (A0…A4, `Sheets::FORMATS`) and `orientation`
(`portrait`, `landscape`), A0 upright by default, any other value an `InvalidArgumentException`
(`invalid_parameters`); the viewBox is the page times the scale, so the units of a sheet are mm of the object.
The scale bar is at the bottom left, in a band that rows leave free (`Sheets::band()`). A piece that does not fit
alone on a row (`fits()`), is not put on the sheets: it has a file in `drawings/` and a row of the index with
no sheet, and counts in `oversize`. With `reduce`, `RecordDrawings::forExport` gives each piece a `redraw(n)`
that draws it again at 1:n, scale bar kept (`Renderer::withPiece(…, $bar)`); `Sheets::reduced()` takes the
smallest n at which it fits (at most 100) and places it with `scale(k)`, k = scale of the sheet / n, which
brings it to size, line widths and texts included, because the Renderer states those in mm on paper at the scale
it is given. The controller says how many in the `X-Lap-Reduced` and `X-Lap-Oversize` headers.
With `pdf` the sheets are also written as `plates.pdf` by `Lap\Pdf`: `rsvg-convert` run without a shell, the
sheet files as separate arguments, one page each, with a time limit; where the program is not installed
`lap_pdf_unavailable` is answered before anything is drawn, and `lap_pdf_failed` when it fails. The program is in
both Dockerfiles with a Calibri-compatible font (Carlito), which the default style asks for.

## Export

`GET /api/lap/{tb}/export` (`Lap\Exporter`, administrators) writes a zip with `lap_data.json` and the
folders `0000/`, `0001/`… (5000 files each). It takes the search parameters of the record export.

Object ids, class and relation declarations and resource URLs are made anew; everything else is written
as stored. What a Deposit database needs, found in its published source (GPL-3.0; behaviour only,
nothing copied):

- every descriptor name is declared as a class too, or its value is dropped;
- object-valued descriptors carry their `dtype`; object ids are integers; relations go both ways;
- with `local_folder` null, a stored resource is found by bare file name in the numbered folders next to
  the JSON. File names are therefore unique across folders, without regard to case.

The JSON is ASCII, and whole decimal numbers keep their `.0`. On the data of the pilot project the
export imports again with every drawing identical, and the Deposit library (1.6.36) reads it: 884 drawings
with the same geometry, descriptors and relations as the source, every photo and reconstruction file in the zip
(19 photo frames that had no image file in the source are not exported). **Not yet verified: opening it in the
LAP application itself.**

## Code

`lib/Lap/`: `Archive` (safe reading), `Deposit` (reads the graph), `Drawing` (identity,
comparison, merge, summary; no I/O), `Importer`, `Redraws` (which drawing replaces which), `Plugin` (activation, settings), `Geometry` (WKT),
`Renderer` (SVG; no I/O), `Cutout` (photo), `RecordDrawings`, `Sheets`, `Exporter`. Controller `Lap`.
The settings are the `lap` attribute of the parent table and include the name of the plugin table, which
does not change when the parent is renamed; `bdus_lap_drawings.table_name` follows the rename and is
cleared when the table is dropped.
