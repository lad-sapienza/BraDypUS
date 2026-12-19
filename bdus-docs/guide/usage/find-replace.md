---
title: Find & replace
---

# Find & replace <Badge type="tip" text="v5.0.0" />

The **Find & replace** module lets you bulk-update a field across all records
that match a search value. It is available from the sidebar (admin privilege required).

![SearchReplaceView with table selector, field selector, and find/replace fields](/images/v5/usage/find-replace.png)

## How to use

1. Select the **Table** from the first dropdown.
2. Select the **Field** to operate on from the second dropdown (the list updates based on the selected table).
3. Enter the value to **Find**.
4. Enter the **Replacement** value.
5. Click **Replace** and confirm. The message that follows says how many rows were changed.

The columns that link records together (`id`, and `id_link` in plugin tables) cannot be replaced.

## Case sensitivity

The search is exact (case-sensitive) by default. Partial matches within a field
value are replaced — i.e. if the field contains `"Early medieval"` and you search
for `"medieval"`, the entire occurrence will be replaced.

## History and undo <Badge type="tip" text="v5.35.1" />

Every record that the replacement changes keeps its earlier state in its history, so it can be
restored. A replacement in a plugin table is recorded in the history of the record the row belongs
to. The replacement and its history are saved together: if one fails, nothing changes.

On large tables the replacement can take some time (tens of seconds for 100,000 records on
PostgreSQL) and the history grows by one copy of each changed record.

::: warning
Restoring works one record at a time: there is no single "undo" for a whole replacement.
To restore a plugin row, select its plugin section when restoring.
Create a [backup](/guide/usage/backup) before running large replacements.
:::
