---
title: Records (CRUD)
---

# Records <Badge type="tip" text="v5.0.0" />

## Browsing records

Select a table from the sidebar, then click **Data management** to open the
record list (**DataView**). The list shows the configured [preview fields](/guide/setup/preview-config)
in a paginated table.

![DataView showing a paginated record table with column headers and row data](/images/v5/usage/dataview-list.png)

Controls in the DataView toolbar:

| Control | Action |
|---|---|
| **Query bar** | Type to search the preview fields; the list follows as you type |
| **Filters** | Open the Builder (nested AND / OR conditions) or the SQL tab — see [Search & filter](/guide/usage/search) |
| **Columns** | Toggle which columns are visible |
| **Export** | Download the matching records as CSV, XLSX or JSON |
| **Saved searches** | Run, save or share a search |
| **Chart**, **Map**, **Timeline**, **Harris Matrix** | Open the matching view over the records of the current search (the last two only for tables that have the plugin) |
| **New record** | Create a new record |

On small screens everything but the query bar and **Filters** moves into a
**⋯** menu, and **New record** is the round **+** button.

Click any row to open that record in **RecordView**.

## Reading a record

RecordView displays all field values for a single record, organised into sections:

- **Core fields** — the table's own columns
- **File gallery** — attached images and documents
- **Plugin tables** — inline editable sub-tables
- **Related records** — cross-table links defined in Config → Relations
- **Stratigraphic relations** — RS panel (if configured)
- **Bibliography** — Zotero citations (if configured)

![RecordView showing a record with field values, a file gallery, and an RS panel](/images/v5/usage/record-view.png)

### Previous / Next <Badge type="tip" text="v5.13.0" />

When you open a record by clicking a row in the record list, the header shows
a small navigation bar — **‹ 61 / 103 ›** — that lets you step through the
records of *that list* without going back to it each time.

- The order is exactly the one the list was showing: its **sort** and its
  **search** (text, Builder, SQL or a link's filter). The bar reaches every
  matching record, not only the ones on the page you clicked from.
- The **←** and **→** keys do the same, as long as no field has the focus.
- The bar is hidden while you are **editing** a record: save or cancel first.
- It appears only when you arrive **from the list**. A record opened from a
  link (a related record, a map popup, the Harris Matrix) or from a bookmark
  has no list to walk through, so no bar is shown.
- It survives a page refresh, but it is remembered per browser tab: close the
  tab and it is gone.
- The browser's **Back** button and the *back to list* link at the top still
  return to the list, whatever number of records you stepped through.
- Lists with more than **5000** matching records are walked only up to the
  5000th, and the counter shows it (**‹ 12 / 5000+ ›**).

![A record opened from a filtered list: the header shows ‹ 3 of 48 › and the arrows](/images/v5/usage/record-nav.png)

The position is computed when you open the first record: if other users add or
delete records meanwhile, the order you are walking does not change until you
return to the list and open a record again.

## Creating a record

Click **New** in the DataView toolbar (or the floating **+** button).
An empty edit form opens with all fields blank (or pre-filled with defaults).

Fill in the fields and click **Save**. Required fields are marked and the form
will not save until all required values are provided.

![RecordEdit form with several fields filled in and the Save button visible](/images/v5/usage/record-edit.png)

## Editing a record

Open a record in RecordView and click **Edit** in the header, or press **E** <Badge type="tip" text="v5.24.3" />
(as long as no field has the focus). The same form used for creation opens with
current values pre-filled. **Ctrl+S** / **Cmd+S** saves and keeps the form open.

- Changes are not saved until you click **Save**.
- Navigating away with unsaved changes triggers a confirmation dialog.
- Validation errors are shown inline next to each offending field.

## Deleting a record

In RecordView, click the **Delete** button in the record header. A confirmation
dialog prevents accidental deletion.

If the record has **files that only it uses**, the dialog lists them and asks, **for each one**, whether to
**keep** it (it stays in the Files table without any record, as an *orphan*, and you can attach or delete it
later) or **delete** it together with the record; *Keep all* / *Delete all* set them at once. The default is
*keep*: a file is never lost without being asked. A file that is also attached to another record is not
listed and is never deleted: only the link to the deleted record goes.

Deleted records are soft-deleted and can be recovered from
[Deleted records](/guide/usage/deleted-records) for a configurable retention period.

## File attachments

### Viewing files

In RecordView (read mode), the file gallery panel shows all files attached to
the record. Clicking any **thumbnail or filename** opens an in-app preview
without leaving the page:

- **Images** — displayed in a fullscreen lightbox overlay. When the record has more than one
  image, use the arrows (or the ← → keys) to step through them without closing the viewer.
- **Documents** (PDF, etc.) — displayed in an inline viewer panel.

### Managing files (edit mode)

In RecordView (edit mode), the file gallery panel allows:

| Action | How |
|---|---|
| **Upload** | Click *Upload file* or drag & drop a file anywhere on the drop zone |
| **Link existing** | Click *Link existing file* to pick a file already in the library — no re-upload needed |
| **Reorder** | Drag the grip handle to change the display order |
| **Edit** <Badge type="tip" text="v5.31.0" /> | Click the pencil icon to open the file's details (description, keywords, custom fields, *public*, replace the binary) in a side panel, without leaving the record; your unsaved edits of the record are kept. Only for files you may change |
| **Unlink** | Click the chain icon (🔗) to remove the file from *this record only* — the file is kept in the library |
| **Delete** | Click the trash icon to permanently delete the file from the whole application |

Images are automatically downscaled on upload if **Max image size** is set in
[App settings](/guide/setup/main-app-config), and optionally converted to a
standard web format (WebP/JPG) if format conversion is enabled there too.

### Files table

The **Files** table (sidebar → *Files*) lists all files
uploaded to the application, regardless of which record they are attached to,
with the same query bar as any table. For each file you can:

- Browse thumbnails and previews (click a thumbnail to open it inline), as a table or as cards
- Open its details to edit the description, keywords, attribution and any custom field
- See which records the file is linked to
- Filter for **orphan files** (*Linked records → has no link*) and for files linked to a given table
- **Replace** the file binary while keeping metadata
- **Delete** the file permanently, one by one or a selection at once

See [Files](/guide/usage/files).

## Duplicating a record

In RecordView (read mode), click **Duplicate** in the record header. A new record
is immediately created with all the same field values. You are then taken directly
to the new record so you can review and adjust it before saving.

The `creator` field of the duplicate is automatically set to the logged-in user.
Privilege required: **add new**. If the table has [system fields](../setup/adding-columns.md#system-fields), the copy gets new creation and update values.

The administrator can switch the action off table by table: in
*Configuration → Tables → (table)*, turn off **Allow duplicating records**
<Badge type="tip" text="v5.33.0" />. The **Duplicate** button then disappears for that table and the API
answers `duplicate_not_allowed`. Duplication is on by default.

## Manual links

Manual links connect any two records across any two tables without requiring a
formal FK relation to be defined in Config. They appear in their own section in
RecordView, grouped by target table.

### Adding a manual link

In RecordView (edit mode), open the **Linked records** section:

1. Click **Add link**.
2. Select the target table.
3. Type to search for the target record.
4. Optionally type a **relation label** — a short free-text description of what
   the link means (e.g. `cites`, `is part of`, `parallels`). The label is shown
   as a small chip next to the link in both records.
5. Select the record from the autocomplete list; the link is saved immediately.

::: tip Typed links
The relation label turns a generic link into a **typed** link. You can use any
label you like — there is no controlled vocabulary enforced by the system.
Typed links are the foundation for the planned **graph visualisation** feature
(C2), which will render the network of typed links as an interactive diagram.
:::

### Graph view

When at least one link exists, a small icon button appears in the **Linked records**
section header. Click it to switch between the default list view and an interactive
**graph view**:

- The **current record** is shown as an orange node in the centre.
- **Linked records** appear as blue nodes labelled with their identifier value.
- **Edges** carry the relation label if one was assigned.
- **Click any node** to navigate directly to that record.
- Use the mouse wheel to zoom; drag to pan.

The graph uses a force-directed layout and is read-only — add or delete links from
the list view.

### Deleting a manual link

In edit mode, click the **×** button next to the link. Links are bidirectional —
deleting it removes it from both records.

::: info
Manual links are stored in the `bdus_userlinks` system table. They are
**not** affected by deleting the linked record — orphaned link entries are
cleaned up when the surviving record is next opened.
:::
