---
title: Dashboard
---

# Dashboard <Badge type="tip" text="v5.33.0" />

The home page is a **dashboard** made of *blocks*. Out of the box it shows the welcome text and one card per
module, as it always did; administrators and users can change it.

## Block types

| Block | Shows |
|---|---|
| **Text** | Markdown (HTML is allowed too). The welcome text is the first text block of the project. |
| **Shortcut** | A card that opens a module, or the *new record* form of a table. |
| **Counter** | One number: how many records a [saved query](./search) finds. Optional *warning* and *danger* thresholds colour it. Click to open the query in the Data view. |
| **List** | The first rows (up to 20) of a saved query, in a compact table. Click a row to open the record. |
| **Chart** | A saved [chart](./charts), drawn in place. |
| **Recent activity** | The latest changes from the [history](./versions): everyone's or only yours, up to 20. |

A counter, a list or a chart **points at** the saved query or chart: change the query and the dashboard follows.
If the query or chart is deleted the block says *No longer available* (an administrator can then edit or remove it).

## Who sees what

A dashboard is put together, in this order, from:

1. the **project** blocks (everybody);
2. the blocks of **every group** you belong to;
3. **your own** blocks.

Two blocks that point at the same query or chart appear once. Every block is evaluated with **your** permissions,
not the author's: a counter shows the records *you* may read (group row rules included), and a block on a table
you cannot read is simply not there.

## Customising

Click **Customise** on the home page.

- **My dashboard** — add your own blocks, edit or delete them, move blocks up and down, and hide the project or
  group blocks you do not need (they are listed at the bottom, click one to show it again). Blocks an
  administrator marked **Locked** cannot be hidden or moved.
- **Project** and **Group** (administrators) — add, edit, delete and order the blocks everybody, or the members of
  one group, will see. The first time you edit the project, the default dashboard becomes real, editable blocks.
  The *Users* setting of a block decides whether people may hide it (*hideable*) or not (*locked*).

Limits: at most **20 blocks per scope** (the project, each group, each user) and **30 blocks shown** per person.
Until the project dashboard has been edited, the default blocks cannot be hidden or moved.

## Keep it fast

Each block is a separate request, so a slow one never holds the others. A block that takes more than one second
gets a **Slow** badge in edit mode: prefer saved queries on indexed fields and avoid wide *OR* or cross-table
filters in counters.

::: tip For developers
`GET /api/dashboard` and the other `/api/dashboard` endpoints; design and storage in the
[dashboard plan](/dev/dashboard-plan) and [database](/dev/database).
:::
