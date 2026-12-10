---
title: Database actions
---

# Database actions: your own functions as buttons <Badge type="tip" text="v5.35.0" />

Some operations belong to one project only: "assign these inscriptions to a colleague",
"copy back the text of the published version". You write them as **functions in the
application's database** and register them in BraDypUS, which offers each one as a button and
as an API call. The logic stays in your function; BraDypUS asks for its parameters, calls it in
one transaction and keeps track of what changed.

To change one field to the same value over a whole table you do not need any SQL: use
[Find & replace](../usage/find-replace).

## Requirements

| | |
|---|---|
| Database | **PostgreSQL or MariaDB/MySQL.** SQLite has no stored functions |
| Who registers actions | Super administrators |
| Who runs them | Administrators and super administrators. Each action states the minimum |
| Who cannot | Users who get access through [groups](./groups), API keys, AI assistants ([MCP](./mcp)) |

On a **frozen** application nobody can run actions; on an application that is **off** only super
administrators can.

## 1. Write the function

A function takes three arguments and returns one JSON object. There are two kinds:

| Kind | Runs on | PostgreSQL | MariaDB / MySQL |
|---|---|---|---|
| **record** | the record you are looking at | `(bigint, jsonb, jsonb) returns jsonb` | `(bigint, json, json) returns json` |
| **group** | every record of a search | `(bigint[], jsonb, jsonb) returns jsonb` | `(json, json, json) returns json` |

The arguments are, in this order:

1. the **id** of the record, or the ids of all the records of the search;
2. the **parameters** the user filled in, as `{"name": value}`. An optional one left empty is `null`;
3. the **caller**: `{"id", "name", "email", "level", "groups", "app", "action"}`. It is what
   BraDypUS says: whoever calls the function from another client can write anything there.

The answer may carry a message for the user: `{"message": "…"}`.

**To refuse or to fail, raise an error** (`RAISE EXCEPTION` in PostgreSQL,
`SIGNAL SQLSTATE '45000'` in MariaDB). The error text is shown to the user and nothing is
changed. Returning a message that says "failed" does not undo anything.

Procedures are not accepted, and a function cannot `COMMIT`: this is what makes the whole call
one transaction. Create it in the application's own schema (PostgreSQL) or database
(MariaDB/MySQL) with your usual database tool. On PostgreSQL [Run SQL](./views#where-to-run-this-sql)
works too.

### PostgreSQL

A group action that assigns records to a user:

```sql
create function assign_to(p_ids bigint[], p_params jsonb, p_caller jsonb)
returns jsonb language plpgsql as $$
begin
  update inscriptions set owner = (p_params->>'user')::int where id = any(p_ids);
  return jsonb_build_object('message', 'Assigned');
end $$;
```

A record action that copies fields back from a reference table:

```sql
create function revert_to_published(p_id bigint, p_params jsonb, p_caller jsonb)
returns jsonb language plpgsql as $$
begin
  update inscriptions i set text_epigraphic = p.text_epigraphic, language = p.language
    from inscriptions_published p
   where p.id = i.id and i.id = p_id;
  if not found then
    raise exception 'Record % has no published version', p_id;
  end if;
  return jsonb_build_object('message', 'Fields restored');
end $$;
```

### MariaDB / MySQL

Use a database client, with `DELIMITER` around the body in `mariadb` and `mysql`. **Run SQL cannot
create these functions**: it refuses a body with several statements.

```sql
create function assign_to(p_ids json, p_params json, p_caller json)
returns json modifies sql data
begin
  update inscriptions i
    join json_table(p_ids, '$[*]' columns (id bigint path '$')) as picked on picked.id = i.id
     set i.owner = json_value(p_params, '$.user');
  return json_object('message', 'Assigned');
end
```

::: tip Join the ids, do not search them
Use `JSON_TABLE` as above. `JSON_CONTAINS(p_ids, …)` in a `WHERE` reads the whole list once per
row: on 20,000 records it took 18 s instead of 0.04 s.
:::

::: warning Error 1418 on MariaDB / MySQL
With the binary log on, the server refuses to create a function that writes unless the database
administrator sets `log_bin_trust_function_creators=1`.
:::

On Oracle MySQL actions have not been tried, and the time limit probably does not apply there
to a statement that writes.

## 2. Register it

**Config → Database actions → New action.** The page also has a template of each kind, ready to
copy.

![Config → Database actions: two registered actions, one on search results and one on a single record](/images/v5/setup/db-actions-list.png)

| Setting | Meaning |
|---|---|
| Runs on | One record, or the results of a search. An action appears in one of the two places only |
| Function | Only the functions of the database with the right signature for that kind are listed |
| Table | A table of the application. Not a view, a plugin table or a system table |
| Label, description | What the user reads on the button and in the dialog |
| Who can run it | Administrators (default) or super administrators only |
| Most records per run | Group actions: 500 if left empty, 20,000 at most |
| Time limit | 30 seconds if left empty, 600 at most |
| Parameters | What to ask the user, in order |

Each parameter has a **name** (the key your function reads: lowercase letters, digits and
underscore), a **label**, a **type** and can be **required**:

| Type | The user gets | The function receives |
|---|---|---|
| Text | a text field | a string |
| Number | a number field | a number |
| Yes / no | a switch | `true` / `false` |
| Date | a date picker | `"YYYY-MM-DD"` |
| Menu | the options you list, one per line as `value \| label` | the value |
| User | the users of the application, by name | the user's `id` |
| Vocabulary term | the terms of a [vocabulary](./vocabularies) | the term |

Values are checked on the server and passed to the function as bound parameters.

![The form of an action, with four parameters: a user, a text, a menu and a date](/images/v5/setup/db-actions-form.png)

## 3. Run it

- **On a record:** open it, **Actions**, pick one.
- **On a search:** search or filter in the data view, **Actions**. The dialog says how many records
  the action will run on: **all the results of the search**, not only the page you see. Without a
  search, that is the whole table.

![The Actions menu of a record](/images/v5/setup/db-actions-record.png)

![The run dialog on the results of a search: how many records, and one field per parameter](/images/v5/setup/db-actions-run.png)

If the number changes between the dialog and your confirmation, nothing is run and you are asked
to confirm the new one. More records than the action allows, an error in the function or a time
limit reached: nothing is changed.

## What is recorded, and what is not

Every selected record that the function changed or deleted gets its earlier state in its
[version history](../usage/versions), where it can be restored. This includes its plugin rows.
Its `updated_at` and `updated_by` fields are set, where the table has them.

::: warning History sees only the selected records
Changes your function makes to **other tables**, to records **outside the selection**, to files,
links, stratigraphic relations or geometries, and **records it creates**, are not versioned. The
number of "records changed" counts the selected records only. Take a
[backup](../usage/backup) before an action that goes further.
:::

An action also does not follow BraDypUS's permissions or [locks](./groups) beyond what is said
above: it runs with the rights of the application's database user and can do whatever that user
can. Read a function before you register it, and remember that who can edit it in the database
decides what the button does.

Every run, successful or not, is logged with who, when, which records, which parameters and the
outcome. The log is read through the API: `GET /{app}/api/db-actions/log`.

## Changes, backups and moves

- A function **renamed, dropped or changed** to another signature: the action stays in the list,
  marked as such, and its button disappears.
- A table renamed or removed from the configuration: its actions follow it, or are removed.
- [DBML export](./dbml) does not include actions or functions.
- **Backups** hold the actions, their log and the functions. See [Database backup](../usage/backup)
  for who owns a function after a restore.
- Moving to another database engine: the functions must be rewritten.

## From a script

API keys cannot run actions: a script has to log in as an administrator.

```bash
# on one record
curl -X POST "$URL/$APP/api/db-action/3/run" \
  -H "Authorization: Bearer $TOKEN" -H "Content-Type: application/json" \
  -d '{"id": 17, "params": {}}'

# on the results of a search: first count, then run with that number
curl -X POST "$URL/$APP/api/db-action/4/preview" \
  -H "Authorization: Bearer $TOKEN" -H "Content-Type: application/json" \
  -d '{"search": {"search_type": "fast", "search": "REP01"}}'
curl -X POST "$URL/$APP/api/db-action/4/run" \
  -H "Authorization: Bearer $TOKEN" -H "Content-Type: application/json" \
  -d '{"search": {"search_type": "fast", "search": "REP01"}, "expected_count": 10, "params": {"user": 2}}'
```

`search` is the same as for the record list: `{"filter": …}`, `{"search_type": "fast", …}`,
`{"search_type": "sqlExpert", "querytext": …}` or `{"search_type": "all"}`. The
[API reference](/api-reference/) lists the routes and the error codes.
