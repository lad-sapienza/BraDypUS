# ════════════════════════════════════════════════════════════════════
# Phase 66 — The files table is searched like any table: the virtual `links` field
#
# POST /api/records/bdus_files takes the same filter as every table; `links` is not a column but the
# rows of bdus_file_links: `_empty` / `_nempty` (orphans / linked), `_eq` / `_neq` (a table name).
# The query builder gets the field from GET /api/search/bdus_files/config.
# ════════════════════════════════════════════════════════════════════


# ── 66a. Setup: a linked file (on a record) and an orphan (its record deleted, file kept) ──
POST {{base_url}}/{{app_name}}/api/record/crud_test
Authorization: Bearer {{jwt}}
Content-Type: application/json
{ "core": { "sigla": "G661", "tipo": "g66" }, "plugins": {} }
HTTP 200
[Captures]
rec_keep: jsonpath "$.id"

POST {{base_url}}/{{app_name}}/api/record/crud_test
Authorization: Bearer {{jwt}}
Content-Type: application/json
{ "core": { "sigla": "G662", "tipo": "g66" }, "plugins": {} }
HTTP 200
[Captures]
rec_gone: jsonpath "$.id"

POST {{base_url}}/{{app_name}}/api/record/crud_test/{{rec_keep}}/file
Authorization: Bearer {{jwt}}
[MultipartFormData]
file: file,fixtures/derived_source.png;image/png
HTTP 200
[Captures]
file_linked: jsonpath "$.file.id"

POST {{base_url}}/{{app_name}}/api/record/crud_test/{{rec_gone}}/file
Authorization: Bearer {{jwt}}
[MultipartFormData]
file: file,fixtures/derived_source.png;image/png
HTTP 200
[Captures]
file_orphan: jsonpath "$.file.id"

DELETE {{base_url}}/{{app_name}}/api/record/crud_test/{{rec_gone}}
Authorization: Bearer {{jwt}}
HTTP 200
[Asserts]
jsonpath "$.orphaned_files[0]" == {{file_orphan}}


# ── 66b. Orphans: the file whose record is gone, not the linked one ──
POST {{base_url}}/{{app_name}}/api/records/bdus_files
Authorization: Bearer {{jwt}}
Content-Type: application/json
{ "filter": { "links": { "_empty": true } } }
HTTP 200
[Asserts]
jsonpath "$.status" == "success"
jsonpath "$.data[?(@.id == {{file_orphan}})].id" == {{file_orphan}}
jsonpath "$.data[?(@.id == {{file_linked}})]" not exists


# ── 66c. Linked: the opposite ────────────────────────────────────────
POST {{base_url}}/{{app_name}}/api/records/bdus_files
Authorization: Bearer {{jwt}}
Content-Type: application/json
{ "filter": { "links": { "_nempty": true } } }
HTTP 200
[Asserts]
jsonpath "$.data[?(@.id == {{file_linked}})].id" == {{file_linked}}
jsonpath "$.data[?(@.id == {{file_orphan}})]" not exists


# ── 66d. Linked to a table ───────────────────────────────────────────
POST {{base_url}}/{{app_name}}/api/records/bdus_files
Authorization: Bearer {{jwt}}
Content-Type: application/json
{ "filter": { "links": { "_eq": "crud_test" } } }
HTTP 200
[Asserts]
jsonpath "$.data[?(@.id == {{file_linked}})].id" == {{file_linked}}
jsonpath "$.data[?(@.id == {{file_orphan}})]" not exists

POST {{base_url}}/{{app_name}}/api/records/bdus_files
Authorization: Bearer {{jwt}}
Content-Type: application/json
{ "filter": { "links": { "_neq": "crud_test" } } }
HTTP 200
[Asserts]
jsonpath "$.data[?(@.id == {{file_orphan}})].id" == {{file_orphan}}
jsonpath "$.data[?(@.id == {{file_linked}})]" not exists


# ── 66e. A bad operator is a plain error, not a SQL one ──────────────
POST {{base_url}}/{{app_name}}/api/records/bdus_files
Authorization: Bearer {{jwt}}
Content-Type: application/json
{ "filter": { "links": { "_icontains": "x" } } }
HTTP *
[Asserts]
jsonpath "$.status" == "error"


# ── 66f. `links` exists only on the files table ──────────────────────
POST {{base_url}}/{{app_name}}/api/records/crud_test
Authorization: Bearer {{jwt}}
Content-Type: application/json
{ "filter": { "links": { "_empty": true } } }
HTTP *
[Asserts]
jsonpath "$.status" == "error"


# ── 66g. The builder: the field, its own operators, and the table names as values ──
GET {{base_url}}/{{app_name}}/api/search/bdus_files/config
Authorization: Bearer {{jwt}}
HTTP 200
[Asserts]
jsonpath "$.fields[?(@.value == 'bdus_files:links')].label_key" == "files_links_field"
jsonpath "$.fields[?(@.value == 'bdus_files:links')].operators[0].value" == "_empty"

GET {{base_url}}/{{app_name}}/api/search/crud_test/config
Authorization: Bearer {{jwt}}
HTTP 200
[Asserts]
jsonpath "$.fields[?(@.value == 'crud_test:links')]" not exists

GET {{base_url}}/{{app_name}}/api/search/bdus_files/values?fld=links
Authorization: Bearer {{jwt}}
HTTP 200
[Asserts]
jsonpath "$.values" includes "crud_test"


# ── 66h. The generic list carries what the cards view and the drawer need ──
POST {{base_url}}/{{app_name}}/api/records/bdus_files
Authorization: Bearer {{jwt}}
Content-Type: application/json
{ "filter": { "links": { "_eq": "crud_test" } }, "columns": ["filename"] }
HTTP 200
[Asserts]
jsonpath "$.data[?(@.id == {{file_linked}})].uuid" exists
jsonpath "$.data[?(@.id == {{file_linked}})].ext" == "png"
jsonpath "$.data[?(@.id == {{file_linked}})].is_image" == true
jsonpath "$.data[?(@.id == {{file_linked}})].links[0].tb" == "crud_test"
jsonpath "$.data[?(@.id == {{file_linked}})].can_update" == true
jsonpath "$.data[?(@.id == {{file_linked}})].can_delete" == true
jsonpath "$.file_fields[?(@.name == 'filename')].editable" == true

# other tables get none of it
POST {{base_url}}/{{app_name}}/api/records/crud_test
Authorization: Bearer {{jwt}}
Content-Type: application/json
{ "filter": { "sigla": { "_eq": "G661" } } }
HTTP 200
[Asserts]
jsonpath "$.file_fields" not exists
jsonpath "$.data[0].can_update" not exists


# ── 66i. Previous/Next of the preview: the ordered ids of the whole result ──
POST {{base_url}}/{{app_name}}/api/records/bdus_files
Authorization: Bearer {{jwt}}
Content-Type: application/json
{ "filter": { "links": { "_eq": "crud_test" } }, "ids_only": 1 }
HTTP 200
[Asserts]
jsonpath "$.status" == "success"
jsonpath "$.ids" includes {{file_linked}}
jsonpath "$.ids" not includes {{file_orphan}}
jsonpath "$.truncated" == false


# ── 66j. Cleanup: the files and the record ───────────────────────────
DELETE {{base_url}}/{{app_name}}/api/file/{{file_orphan}}
Authorization: Bearer {{jwt}}
HTTP 200

DELETE {{base_url}}/{{app_name}}/api/record/crud_test/{{rec_keep}}
Authorization: Bearer {{jwt}}
Content-Type: application/json
{ "files": "delete" }
HTTP 200
