---
title: Import data
---

# Import data <Badge type="tip" text="v5.0.0" />

BraDypUS can import records from external files. Open **Import data** from the
sidebar (editor privilege or higher required).

![ImportView showing the file upload area and table selector](/images/v5/usage/import.png)

## Supported formats

| Format | Use for |
|---|---|
| **CSV** | Tabular data — one row per record, first row as column headers |
| **JSON** | Array of objects, field names as keys |
| **GeoJSON** | Geographic features — geometries are imported as geodata |
| **Photos + index** | Bulk photo import with a CSV index file |

## Importing CSV or JSON

The import wizard has three steps:

**Step 1 — Setup:** Select the import type, target table, and upload the file.
Click **Preview** to continue.

**Step 2 — Configure:** BraDypUS reads the first rows and shows a mapping form.

![Field mapping form showing source columns and their mapped target fields](/images/v5/usage/import-mapping.png)

- Map each source column to a target field (or mark it as "ignore").
- Choose a **key field**: the table field used to match incoming rows against
  existing records. If a record with that value already exists it is updated
  (upsert); otherwise a new record is inserted.

An **empty cell** imported into a numeric, boolean or date column is stored as `NULL`
<Badge type="tip" text="v5.29.3" /> (an empty cell in a text column stays an empty text).

**Step 3 — Result:** A summary shows how many records were inserted, updated,
and how many rows could not be matched.

::: tip Transactional import
The entire import runs in a single database transaction. If any row causes an
error, **all changes are rolled back** and no data is written. Fix the file and
try again.
:::

### Large files <Badge type="tip" text="v5.34.1" />

Every import format accepts files up to **2 GB**: the interface sends them in pieces, so the request
size limit of the server does not apply. CSV, JSON and GeoJSON files are read one row at a time, and
photos are copied one at a time, so memory use does not grow with the file.

The import is still a single transaction: an interrupted or refused import leaves **nothing** behind.
Since matching is by the key field, running the same data file again is always safe.

A very large import takes minutes and answers only at the end. The images of BraDypUS wait up to 15
minutes; [a proxy of your own](/guide/deploy/#file-uploads) must wait as long. If a proxy gives up
first, the page shows an error while the server may still finish the import: check the data before
running it again.

## Importing GeoJSON

1. Select the target table (must have geodata enabled).
2. Upload a `.geojson` or `.json` file with a `FeatureCollection`.
3. Select which GeoJSON property to use as the match key, and which table field
   to match it against.
4. Each matched record's geodata field is **replaced** with the feature geometry.
   Non-matching features are skipped.

CSV delimiter (comma, semicolon, tab) is detected automatically from the file.

## Photo import

1. Prepare a ZIP archive containing the image files.
2. Prepare a CSV index file with at least two columns: `filename` (the name
   inside the ZIP) and `record_id` (the id of the record to attach to).
3. Upload both files. BraDypUS validates the index, warns about any missing
   filenames, and links each photo to its record.

Imported photos go through the same [max size / format conversion
settings](/guide/setup/main-app-config#images) as a normal file upload.

## Error handling

If the import transaction fails, no data is written. The error report shows
which row caused the failure so you can correct the source file and retry.
