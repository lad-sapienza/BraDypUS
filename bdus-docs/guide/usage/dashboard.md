---
title: Dashboard
---

# Dashboard <Badge type="tip" text="v5.33.0" />

The home page is a **dashboard** made of *blocks*. Out of the box it shows the welcome text and one card per
module, as it always did; administrators and users can change it.

![Home page with the welcome text, module shortcuts, a counter, a list from a saved query, a pie chart and the recent activity](/images/v5/usage/dashboard.png)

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

Click **Customise** on the home page. Everybody gets *My dashboard*; administrators also get the *Project* and
*Group* tabs.

### My dashboard

![Edit mode on My dashboard: each block has buttons to move it up or down and to hide it](/images/v5/usage/dashboard-customise.png)

- **Add block** creates a personal block, which only you see and which you can edit or delete.
- The arrows move a block up or down.
- The crossed-out eye hides a project or group block from your page. Hidden blocks are listed at the bottom:
  click one to show it again. Blocks an administrator marked **Locked** cannot be hidden or moved.

Project and group blocks cannot be edited or deleted from here, so that nobody changes what others see by
mistake.

### Project and group (administrators)

![Editing the project blocks: each one can be moved, edited or deleted](/images/v5/usage/dashboard-project.png)

Here you add, edit, delete and order the blocks everybody (*Project*) or the members of one group (*Group*)
will see. The first time you open *Project*, the default dashboard becomes real, editable blocks. Until then
the default blocks cannot be hidden or moved by anybody.

### Adding a block

![The Add block dialog for a counter: block type, title, saved query, warning and danger thresholds, and whether users can hide it](/images/v5/usage/dashboard-add-block.png)

Choose the **Block type** and fill in what it asks for. The **Title** is optional: without one, a block built on
a saved query or chart takes its name. For project and group blocks, **Users** decides whether people may hide
or move it (*Users can hide it*) or not (*Locked*).

To use a counter, a list or a chart, first save the [query](./search) or the [chart](./charts). If other people
must see the block, save a query or chart they are meant to see: the numbers are always computed with their own
permissions.

Limits: at most **20 blocks per scope** (the project, each group, each user) and **30 blocks shown** per person.

## Keep it fast

Each block is a separate request, so a slow one never holds the others. A block that takes more than one second
gets a **Slow** badge in edit mode: prefer saved queries on indexed fields and avoid wide *OR* or cross-table
filters in counters.

::: tip For developers
`GET /api/dashboard` and the other `/api/dashboard` endpoints; storage in
[database](/dev/database).
:::
