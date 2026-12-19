---
title: Database backup
---

# Database backup <Badge type="tip" text="v5.0.0" />

The **Backup** module creates and manages snapshots of your database.
Who can do what <Badge type="tip" text="v5.28.0" />:

| Action | Who |
|---|---|
| See the list and create a backup | Anyone who can edit records: level Writer, or a [group](../setup/groups) that may update some table (a safety copy before a big edit) |
| Download or delete a backup | Admin |
| Restore a backup | Super admin |

A backup holds every table, whatever the group rules and locks say, so only an
admin can take the file out of the server.

Open **Backup** from the sidebar.

![BackupView showing a list of existing backups with date, size, and action buttons](/images/v5/usage/backup-list.png)

## Creating a backup

Click **Create backup**. A timestamped dump is created and stored in
`projects/{app}/backups/`. The filename includes the date, time, and database
engine: `{prefix}_{YYYY-MM-DD_HH-MM-SS}_{engine}.sql`.

| Engine | How the dump is created | External tool required |
|---|---|---|
| SQLite | Native PHP/PDO — no CLI tools needed | No |
| MySQL / MariaDB | `mysqldump`, stored functions included <Badge type="tip" text="v5.35.0" /> | Yes — `mysqldump` and, to restore, `mysql` must be in `$PATH` |
| PostgreSQL | `pg_dump` | Yes — must be in `$PATH` |

## What a backup does not hold

A backup is a dump of the **database**. The files that live next to it on the server are not in it:
the uploaded files (`projects/{app}/files/`) and, with the [LAP plugin](../system-plugins/lap), the
photos and other working files of the drawings (`projects/{app}/lap/`). Include these folders in the
backups of the server.

## Downloading a backup

Click the **Download** icon next to a backup to save it to your computer.

## Restoring a backup

::: warning Super-admin required
Restore requires super-admin privilege.
:::

Click **Restore** next to a backup. A confirmation dialog warns you that the
current database will be **completely replaced** by the backup contents.

On **MySQL / MariaDB** <Badge type="tip" text="v5.35.0" /> the file is run by the `mysql` client,
so tables, views, triggers and stored functions all come back. They are created as the
application's database user, whoever owned them before: a function or view that ran with another
user's rights (`SQL SECURITY DEFINER`) now runs with the application's. With the binary log on,
creating functions again may need `log_bin_trust_function_creators=1`. A restore stops at the
first error, and what came before it is already restored.

After confirmation, the restore runs and you are redirected to the login page.
Log in again to use the restored application.

## Deleting a backup

Click **Delete** next to a backup to permanently remove it from disk.

## Backup retention

BraDypUS does not automatically delete old backups. Manage disk usage by
periodically deleting older snapshots or downloading and archiving them externally.

## Recommended practice

- Create a backup **before any structural change** (adding/removing tables or fields).
- Create a backup **before a bulk import or find-and-replace** operation.
- Download and store backups externally on a regular schedule.
