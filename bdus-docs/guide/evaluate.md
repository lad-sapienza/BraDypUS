---
title: Is BraDypUS right for your data?
---

# Is BraDypUS right for your data?

A short checklist to decide whether a dataset or a project is worth moving into
BraDypUS, written for people and for the assistants (LLMs, agents) that help them.
Each section ends with a link to the page that goes deeper.

## What BraDypUS is

A web application for **relational data about things that are described, related and
located**: archaeological contexts and finds, museum or archive records, bibliographic
or prosopographic data, field surveys. You define the tables and fields yourself; the
application provides forms, lists, search, import/export, users and permissions,
versions of every record, files, maps and print templates on top of them.

- Free software ([AGPL-3.0](https://github.com/lad-sapienza/BraDypUS/blob/v5/bdus-api/LICENSE)),
  self-hosted: your server, your database. No hosted service.
- PHP API + Vue single-page app; runs on **SQLite**, **MySQL/MariaDB** or **PostgreSQL**,
  normally from Docker images ([requirements](/guide/environment/system-requirements)).
- Several independent applications (databases) can live on one installation.

## It is a good fit when

- Your data are **several tables linked to each other** (a context has many finds, a
  find belongs to a site, a record cites sources), possibly now living in spreadsheets
  or an Access/FileMaker file.
- You need a **shared database with accounts**: people who only read, people who edit,
  reviewers who see only a slice, and records that must be **frozen** once published
  ([groups & locks](/guide/setup/groups)); each group can also have its own **record
  layout** (which fields, in which order, the cataloguer, the reviewer or the reader
  sees), as a convenience only ([record layouts](/guide/setup/record-layouts)).
- You want **controlled vocabularies**, validation (not empty, unique, range, regex) and
  a **history of every change** with the possibility to restore a previous version
  ([versions](/guide/usage/versions)).
- Some records have **geometry** (points, lines, polygons) to show on a map, or a
  **chronology** (also vague: "c4l BCE", "post quem") to put on a timeline
  ([geodata](/guide/system-plugins/geodata), [fuzzy dates](/guide/system-plugins/fuzzy-date)).
- You work with **stratigraphy**, radiocarbon dates, skeletal inventories, Zotero
  bibliographies or Pleiades places: these are built in
  ([system plugins](/guide/system-plugins/)). Pottery drawings made with the **Laser Aided
  Profiler** can be [imported](/guide/system-plugins/lap), linked to the records, downloaded as
  SVG ready for print (line styles, caption from record fields) and exported back as a LAP database, all of them or those of a search The drawings of a search can also be taken as SVG sheets with a CSV index, to compose plates in a drawing program; BraDypUS does not lay out plates.
- You would like an **AI assistant** to answer questions about the data, draft reports
  from counts and breakdowns, or help enter records from a description. BraDypUS offers
  an optional, off-by-default [MCP endpoint](/guide/setup/mcp): the assistant sees and
  changes only what its API key allows (a key can belong to a user, with that person's groups,
  and be read-only), writes are checked like in the interface
  and need your confirmation, and every change is in the history. It can also read and
  change the Zotero references and the manual links between records. Everything it reads goes
  to the provider of the model, so do not connect data you may not share with it.
- Files (photos, documents) have to be **attached to records**, in bulk if needed
  ([files](/guide/usage/files), [import](/guide/usage/import)). A separate frontend or
  website can ask for them in **smaller sizes** (thumbnails, previews): you define named
  *presets* in the configuration (**Config → Images**) and the images are generated on first request and cached
  ([derived images](/guide/usage/files#derived-images)).

## It is probably not the right tool when

- The data are **one flat table** nobody else edits: a spreadsheet is simpler.
- You need **analytics over very large, append-only data** (millions of rows to
  aggregate): use a data warehouse or a GIS database; BraDypUS can hold the
  descriptive records next to it.
- You need a **public, hosted website** out of the box: BraDypUS is the editing and
  research database; publishing is done through its [API](/guide/api/) or exports.
  Note that uploaded files are read through `GET /{app}/api/file/{uuid}`, which needs a signed-in
  person or API key allowed to read them (through the records they are attached to, or a group rule on
  the files table: [files](/guide/usage/files#who-can-see-and-change-a-file)); the folder
  `projects/{app}/files/` is not reachable by address at all. The **derived sizes** go to
  anyone only when the preset is *public* **and** the file is marked *public* (otherwise they need someone
  who may read the original): material that must stay private must not be marked public.
  A public form can **write** through an API key restricted to creating rows in one table
  (the key sees nothing back, the server can stamp the date and the key used, and the API limits
  requests per key and per address); personal data collected that way can be deleted or anonymised
  after a time with the retention command, history included ([Deploy](/guide/deploy/#deleting-old-records-retention)).
- You need **permissions per field** or a **workflow engine** with notifications:
  BraDypUS's own permission engine works per table and per row (access is given through groups, with the system groups Reader, Self writer and Writer for the usual roles; a rule can use group
  attributes, e.g. "the records of my site", and pin the value a field may take when
  records are created or saved), and locks freeze rows; there is nothing finer. A group's *record layout* chooses which template (fields, order, sections) its
  members get, but it is a convenience: a field it leaves out is still reachable through the API, search and
  export; a layout can also show a field read-only or under another label, but only on screen: the server does not know. Hidden columns, rows per role and a draft → review →
  validated flow can still be had with **SQL views and triggers** in the database
  ([SQL views as tables](/guide/setup/views)), at the price of writing that SQL and
  of the limits that page lists (tried on MariaDB and PostgreSQL; no notifications).
  BraDypUS registers such views and knows whether they can be written, but never creates them or writes their SQL: on PostgreSQL and MariaDB a view on one table is writable as it is; on SQLite it is read-only (fine for charts and the API) unless you add `INSTEAD OF` triggers yourself.
  An operation of your own on one record or on the results of a search ("assign these to a
  colleague") can be a [database action](/guide/setup/database-actions): a function you write in
  SQL, offered as a button to administrators only. It needs PostgreSQL or MariaDB/MySQL, and it
  is not a workflow engine: no scheduling, no notifications.
- You cannot host and back up a small web application.

## What your data must look like

| BraDypUS expects | What it means for your data |
|---|---|
| A table per kind of thing | One sheet or file per entity; mixed sheets must be split first |
| Primary key `id` on every table | Created automatically if missing; your own identifier becomes a normal field |
| Relations between tables | Stored as an `id` of the other table; a `ref:` in the DBML (or **Config → Relations**) creates the foreign key and the linked-records panel on both sides, and a *select* field "from table" lists the other table's records; the two columns must be both numeric or both text (a FK pointing at a label column instead of `id` is refused, `relation_type_mismatch`) |
| Controlled values | Vocabularies (lists) for `select` / `multi_select` / `combo_select` fields |
| Text, long text, Markdown, date, yes/no, select | The field types; numbers are stored as text or integer and validated with rules, not as a separate numeric type |
| Tables that already exist in a database | They are **registered**, not copied: **Config → [Database objects](/guide/setup/database-objects)** lists the tables and SQL views the database has and BraDypUS does not know, and activates them. Each needs an `id` column; a view that can be written needs a `creator` column too |
| Geometry as WKT / GeoJSON | Enabled per table with the Geodata plugin; GeoJSON is imported onto existing records |

Checklist before deciding, answer these about your data:

1. How many tables, and how are they linked? (Draw it: boxes and arrows.)
2. Is there a natural identifier per table? Is it unique?
3. Which columns have a closed list of values?
4. Are there geometries, uncertain dates, stratigraphic relations, bibliographic references?
5. Who edits, who only reads, who must see only part of the data?
6. Do some records have to become read-only once validated?
7. Must some roles not see some *columns*, or move records through states
   (draft → review → validated)? That is possible with SQL views, not with the
   permission screens: [SQL views as tables](/guide/setup/views).
8. Where do files live, and how are they named so they can be linked to records?
   Will a frontend or website show the images? Then decide the sizes it needs: they become
   *presets* (e.g. `thumb`, `medium`) and each is a stable URL per image
   ([derived images](/guide/usage/files#derived-images)).

## How much work is a move

Typical order, from cheapest to most expensive step:

1. **Describe the schema** in DBML (a plain-text format) and import it in one go:
   tables, labels, vocabularies and foreign keys are created together
   ([DBML import](/guide/setup/dbml)). This is the step an assistant does well.
2. **Import the rows** from CSV or JSON, with a mapping from columns to fields and a key
   field for update-or-insert; the whole import is one transaction, so it either
   succeeds or changes nothing; files up to 2 GB are accepted, and a very large one takes
   minutes ([import](/guide/usage/import)).
3. **Check the result** with the schema validator and a few records opened by hand
   ([validation](/guide/setup/finalizing-setup)).
4. Users, groups and print templates, which depend on how you work, not on the data.

For a handful of well-formed tables this is an afternoon; the real cost is almost
always cleaning the source data (duplicates, free text that should be a vocabulary,
identifiers that are not unique), not BraDypUS itself.

## Go deeper

- [Creating an application](/guide/create-app/) and [Setup](/guide/setup/) — step by step
- [Search and filters](/guide/usage/search), [export](/guide/usage/export), [API](/guide/api/)
- [Developer documentation](/dev/) — architecture, database, record lifecycle
- For an assistant that has to **start a new application from existing data**, the
  repository ships a ready-made skill: `skills/bradypus-bootstrap` (see
  [llms.txt](https://docs.bdus.lad-sapienza.it/llms.txt)).
