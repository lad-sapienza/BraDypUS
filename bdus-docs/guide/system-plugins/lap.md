---
title: Laser Aided Profiler
---

# Laser Aided Profiler (LAP) drawings <Badge type="tip" text="v5.35.0" />

The LAP plugin imports the pottery drawings made with the
[Laser Aided Profiler](https://www.laseraidedprofiler.com) and attaches them to the records of your
pottery table. Databases of different seasons can be imported one after the other, in any order.

The plugin is not made or endorsed by the authors of the Laser Aided Profiler. It reads the JSON files
their software saves. Drawing the profiles inside BraDypUS and exporting back to the LAP are not
available yet.

## Enabling the plugin

As a super administrator, go to **Config → Tables**, select the table that holds the pottery, find
**Laser Aided Profiler (LAP) drawings**, choose the settings and click **Activate**.

| Setting | Meaning |
|---|---|
| Field matched with the LAP id | The field whose value is compared with the id of a drawing, for example the inventory number. Spaces around a value are ignored |
| Keyword of imported photos | Added to every imported photo in **Files** (`lap` by default), so that you can find them and do not delete them as orphans |
| Ignore a final -D1, -D2… | Several drawings of one object (`INV_12-D1`, `INV_12-D2`) all match the record `INV_12` |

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

If a wrong id had attached a drawing to **another record**, the corrected id **moves** it, with its
photos. A drawing you attached by hand is never moved. When a drawing stays on a record whose value is
not its id, the preview marks it and the CSV includes it.

## Importing several seasons

- A drawing is recognised by its **creation date and time**, not by its id: renaming ids in the LAP
  does not create duplicates.
- A newer version never loses a photo that was imported with an older one.
- Two different drawings with the same id are both kept and marked in the preview.

If a merged LAP database has lost its photos, import the yearly databases too, in any order.

## Where the data are

- The summary is in `{table}_lap`.
- The **complete original data** of every drawing, including the geometry, is kept in the database.
- Photos are in **Files**, never resized or converted, and linked to the record.
- The other files of the LAP database (its reconstruction drawings, RTI) are kept in
  `projects/{app}/lap/`. Include this folder, and `projects/{app}/files/`, in your
  [backups](/guide/usage/backup).

Large databases need memory on the server: the import raises the PHP memory limit to 1 GB for itself,
and the server must have it available.
