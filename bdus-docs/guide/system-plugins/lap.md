---
title: Laser Aided Profiler
---

# Laser Aided Profiler (LAP) drawings <Badge type="tip" text="v5.37.0" />

The LAP plugin imports the pottery drawings made with the
[Laser Aided Profiler](https://www.laseraidedprofiler.com) and attaches them to the records of your
pottery table. Databases of different seasons can be imported one after the other, in any order, and
exported back for the LAP.

The plugin is not made or endorsed by the authors of the Laser Aided Profiler. It reads the JSON files
their software saves, and writes files of the same format.

It was tried on databases saved by the LAP 4.3 and 4.4 (Deposit 1.6.54). A new version of the LAP or of
Deposit may change the format: if an import or an export stops working after an update of the LAP, please
report it.

## Enabling the plugin

As a super administrator, go to **Config → Tables**, select the table that holds the pottery, find
**Laser Aided Profiler (LAP) drawings**, choose the settings and click **Activate**.

![The LAP section of the table settings, with the field matched with the LAP id and the suffix](/images/v5/lap/lap-config.png)

| Setting | Meaning |
|---|---|
| Field matched with the LAP id | The field whose value is compared with the id of a drawing, for example the inventory number. Spaces around a value are ignored |
| Suffix of several drawings of one object | Your naming rule, with `{n}` for the number. With the default `-D{n}`, `INV_12-D1` and `INV_12-D2` match the record `INV_12`. Empty: no suffix |

Agree on the rule before drawing, and type it the same way in the LAP. A drawing whose whole id is the
value of a record always matches that record; the suffix is removed only when it is not. Choose a
separator your values do not use: with `_{n}` and values like `2026_12`, an id with no record could be
read as drawing 12 of `2026`, and **Create record** would create `2026`. The page warns you when values
of the field end like the suffix.

Activation creates the plugin table `{table}_lap`: one read-only row per drawing, with the LAP id,
source, radius, diameter, rim / bottom / lid, EVE, dates and software version. You can search and
filter these fields like any other.

**Deactivate** hides the plugin. The data stay and come back when you activate it again.

## What to upload

- A **zip** of the LAP database folder: the `.json` file and the numbered folders (`0000`, `0001`…)
  that hold its photos. `_backup`, `_deleted` and `_thumbnails` are ignored, so you can leave them out
  to make the archive smaller.
- Or the **`.json` file alone**, without photos.

Only the JSON format is read. If your database is saved in another format, save it as JSON from the LAP
software first. The upload can be up to 2 GB and is sent in pieces.

## Importing

An administrator opens **Import data → LAP**, chooses the table and the file, then clicks
**Preview**. Nothing is written until you click **Import**. The preview lists every drawing with what
would happen to it, and the record it matches.

![The preview of an import: counts, and for each drawing whether it is new and which record it matches](/images/v5/lap/lap-import.png)

| Status | Meaning |
|---|---|
| New | Not imported before |
| Updated | The stored version is older: it is replaced |
| Completed | The drawing did not change, but the file has something that was missing, such as a photo |
| Older | The stored version is newer: it is kept |
| Identical | Nothing to do |
| Empty | No id and no profile: skipped |

A drawing without a matching record is not lost: it **waits**. For each one you can leave it waiting,
create a record, give the number of an existing record, or skip it. Later, **Attach matching** at the
bottom of the page attaches all waiting drawings whose record now exists.

The import is all or nothing: if one drawing cannot be written, nothing is changed. Creating a record
follows the rules of the table, so it fails if other required fields exist.

## Correcting mistakes in the ids

Ids are typed by hand in the LAP, so some will not match: `2026-1`, `2026_01`, `2026-001`.

1. After the preview or the import, **Download excluded as CSV**: every drawing left out, with the
   reason and, when a value of your table differs only in separators, letter case or leading zeros, that
   value as a suggestion. Nothing is ever attached on a suggestion.
2. Correct the ids **in the LAP**.
3. Import the databases again, all of them if you like. What did not change is left alone
   (**Identical**), what was already newer is kept (**Older**), and the corrected drawings are matched.

If a wrong id had attached a drawing to **another record**, the corrected id **moves** it. A drawing you attached by hand is never moved. When a drawing stays on a record whose value is
not its id, the preview marks it and the CSV includes it.

## Importing several seasons

- A drawing is recognised by its **creation date and time**, not by its id: renaming ids in the LAP
  does not create duplicates.
- A newer version never loses a photo that was imported with an older one.
- The reconstruction of a drawing is replaced by that of a newer version, when the file brings one.
- Two different drawings with the same id are both kept and marked in the preview, unless you switch on
  [redraws](#drawing-a-piece-again).

If a merged LAP database has lost its photos, import the yearly databases too, in any order.

## Drawing a piece again <Badge type="tip" text="v5.37.1" />

A piece is sometimes drawn more than once to improve the drawing. By default BraDypUS keeps every
drawing, since two drawings with one id might be two objects. In the table settings, switch on **A drawing
made again replaces the earlier one** to change this:

- Drawings with **exactly the same LAP id** (suffix included, letter case and separators count) are
  versions of one piece: the one with the **latest creation date** is the current one.
- The others are **kept**, with their data and photos, but they are no longer counted: the record, the
  sheets for plates and the "records with drawings" search show the current drawing only, and captions
  are numbered on current drawings. On the record they are listed under **Previous versions**, each
  with its SVG.
- Different ids (`X-D1`, `X-D2`) are different drawings, never versions.
- Nothing depends on the order of the imports, and it is computed again each time: correct an id in the
  LAP and import again, and the drawing is current again; switch the option off and every drawing is back.
- The [export back to the LAP](#exporting-back-to-the-lap) holds every version.

The preview marks redraws and replaced drawings, with a filter and a count. If a piece was redrawn
without the suffix of the first drawings (`X-D1`, `X-D2`, then `X`), the new drawing is a third one: give
it its suffix in the LAP.

## The drawings

A record with drawings shows them in its **LAP** section, to anyone who may read the record: each drawing
(a click opens it full screen) with its LAP id, diameter, rim / bottom / lid, EVE, dates, source and software version. These data are
written by the import only and cannot be added, changed or removed on the record page. A
[record template](/guide/setup/record-layouts) that places the `{table}_lap` fields shows them as a
read-only table, besides the section.
Each can be downloaded as SVG at scale 1:1, 1:2 or 1:3. On paper lines are 0.3 mm wide and text is
2.5 mm high at every scale. In the file each kind of element (section, axis, rim line, details, scale
bar…) is a layer of its own, so it can be selected as a whole in a drawing program. A switch
leaves the photos out. Drawings are made on request from the imported data, so they follow the last
import; they are not saved in **Files**.

- Unless a [caption template](#the-style-of-the-drawings) says otherwise, the caption above the scale bar
  is the value of the field matched with the LAP id, with the suffix and a number when a record has several drawings.
- Unless the style says otherwise, each drawing follows the settings it was saved with in the LAP: side
  of the section, diameter text, photo in front. The LAP applies its current settings when it exports, so one of your exported SVGs can
  differ from the drawing shown here.
- Profile, details, lines and photos are placed as the LAP stores them. Axis, rim and base lines and the
  mirrored contour are rebuilt from the data and can differ slightly. Labels and scale bar are laid out
  for publication, not as the LAP does.
- Of a photo the SVG embeds only the part the drawing shows: cropped to the cut, white outside it, as
  JPEG. The imported photo stays as it is.

![The LAP section of a record: the drawing at 1:1 with the photo of the sherd, and its data](/images/v5/lap/lap-record.png)

## The style of the drawings

A super administrator opens **Config → Tables → (table) → Drawing style**. The page shows a real drawing
and redraws it as you change the values; **Print size** shows it as large as it will be printed (as far
as your screen is true to size). Nothing changes for others until you **Save**. The style applies to the
drawings on the records and to their downloads, not to the export back to the LAP.

![The drawing style page: lines, layout and a live drawing](/images/v5/lap/lap-style.png)

| Part | What you choose |
|---|---|
| Lines | For each kind (section, mirrored contour, axis, rim and base lines, inflection and break lines, measures, details): shown or not, width, colour, solid / dashed / dotted. Fill of the section |
| Layout | Side of the section, photo in front or behind, annotations |
| Texts | Font, size; diameter text: shown, text before and after the number, decimals, comma |
| Scale bar | Shown, length measured, height, line width, colour, distances |
| Caption | A template, see below |
| Metadata | What is written inside the file |

All sizes are **millimetres on paper**, the same at any scale, except the length the scale bar measures.
Where you can choose **As in the drawing**, each drawing keeps what was saved with it in the LAP. A line
marked as dashed in a drawing stays dashed; you decide how dashes look.

### Caption template

Empty, the caption is the usual one. Otherwise write one or more lines:

```
{{inventory_no}} [· {{class}}]
[Ø {{lap.diameter_cm}} cm — ]scale 1:{{scale}}
```

::: v-pre
- `{{name}}` writes a field of the record (a linked value by its label, as on the record), or
  `{{caption}}`, `{{scale}}`, `{{lap.id}}`, `{{lap.diameter_cm}}`, `{{lap.diameter_mm}}`, `{{lap.eve}}`,
  `{{lap.date}}`, `{{lap.source}}`. Use the list under the box to add them.
- A part in square brackets is left out when one of its values is empty; empty lines are dropped.
:::

### Metadata in the SVG

Every file says, invisibly, what it is: caption, identifier of the drawing, application, table, record,
LAP id, scale, diameter, date of the version ([Dublin Core](https://www.dublincore.org) and BraDypUS's
own names). You can add fields of the record, an author and a licence. **Metadata travel with the file**:
add only what may leave the database. Some programs drop them when they import or save a drawing.

## Drawings for plates

BraDypUS does not lay out plates: it gives you the material. In the list of a table with the plugin,
anyone who may read the table opens **Export → Drawings for plates (SVG, PDF)**, chooses the scale, the
page (A0 to A4, upright or landscape; A0 upright by default), whether to include the photos, whether to
add a PDF and what to do with the drawings that do not fit the page <Badge type="tip" text="v5.38.0" />. The zip holds the drawings of the records found (all of them without a
search), in the order of the list:

| In the zip | What it is |
|---|---|
| `sheets/sheet_01.svg`… | Every drawing at the same scale, in rows with the rims aligned. Each drawing is a group named after it, to move as a whole in Inkscape, Affinity or Illustrator. One scale bar per sheet, at the bottom left. Every sheet is exactly the page chosen, at most 100 drawings each |
| `plates.pdf` | Only if asked: the sheets as a PDF, one page each, in vector form, with the photos inside |
| `drawings/…svg` | Each drawing on its own, as downloaded from the record |
| `index.csv` | One row per drawing: file name (without `.svg`), sheet, record, caption, scale, the LAP data and the fields of the record |

The [style](#the-style-of-the-drawings) applies. The sheets are not finished plates: filling the gaps and
choosing what goes where is up to you. Drawings without a profile are listed in the index only.

**The page rules.** A sheet is exactly the page you chose, whatever is on it, and it is on paper what it says:
at 1:3 a drawing of 90 mm measures 30 mm on an A4. A drawing that does not fit the page at that scale is never
enlarged, squeezed or cut: it stays out of the sheets, is listed in `index.csv` with an empty `sheet` and is in
`drawings/`, and the export tells you how many they are. To get them onto the sheets, either choose a larger page
or a smaller scale, or turn on **Draw again, at a scale of their own, the drawings too large for the page**:
each of them is then drawn at the smallest scale 1:n at which it fits, with a scale bar and a caption of its own
(the `scale` column of the index says which, and `{{scale}}` in the caption template follows). A drawing
that does not fit even at 1:100 stays out.

The PDF is written by the server with `rsvg-convert` (librsvg), which the official images contain. On a
manual installation, install it (on Debian and Ubuntu: `apt install librsvg2-bin fonts-crosextra-carlito`);
without it the option answers that the server cannot write PDF files, and the SVG sheets still work. Text
uses the font of the style; where the server does not have it, a similar one is used.

For an automatic and finer layout there is [PyPotteryLayout](https://github.com/lrncrd/PyPotteryLayout),
another project, not connected with BraDypUS. From version 0.3.5 it also takes SVG: give it the files of
`drawings/` and `index.csv` as the table of data.

Many drawings with photos make large files (a PDF of about a hundred drawings with photos is some 3 MB per
sheet) and take a while.

![A sheet of the zip: the drawings at the same scale, rims aligned, one scale bar](/images/v5/lap/lap-sheet.png)

## Exporting back to the LAP

In the list of a table with the plugin, an administrator opens **Export → LAP drawings (zip)**:

- with a search (text, filters or SQL), the zip holds the drawings of the records found;
- without a search, it holds every drawing of the table, **the waiting ones too**.

Unzip it and open `lap_data.json` with the LAP software. Keep the numbered folders (`0000`, `0001`…)
next to it: they hold the photos and the other files.

The zip is a new database made from what BraDypUS keeps, not a copy of the files you imported:

- seasons imported one after the other are one database;
- every version of a [redrawn](#drawing-a-piece-again) piece is there, the replaced ones too;
- the data of each drawing are those of its newest version, with the photos an older one had;
- empty drawings, which are never imported, are not there;
- internal ids and file locations are new, and a file may be renamed to keep names unique.

Changes made in BraDypUS to the records or to the `{table}_lap` summary do not go into the zip.

## Where the data are

- The summary is in `{table}_lap`.
- The **complete original data** of every drawing, including the geometry, is kept in the database.
- The photos of the drawings and the other files of the LAP database (its reconstruction drawings, RTI)
  are kept in `projects/{app}/lap/`, never resized or converted. They are working material of the
  drawing: they do **not** appear in **Files** nor among the files of the record.
- Like `projects/{app}/files/`, this folder is not part of the database
  [backups](/guide/usage/backup): include it in the backups of the server.

Large databases need memory on the server: the import raises the PHP memory limit to 1 GB for itself,
and the server must have it available.
