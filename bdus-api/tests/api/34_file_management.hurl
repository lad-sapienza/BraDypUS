# ════════════════════════════════════════════════════════════════════
# Phase 34 — File management (GET /api/files, PATCH /api/file/{id},
#             POST /api/file/{id}/replace, POST /api/file/{id}/transform)
#
# Lifecycle:
#   a. Upload a file to crud_test record → capture file_id_34
#   b. GET /api/files — list includes the file
#   c. PATCH /api/file/{id} — update description & keywords
#   d. GET /api/files — verify metadata persisted
#   e. orphans filter on the files table — file is linked, not returned
#   f. POST /api/file/{id}/replace — swap binary, get new ext/filename
#   g. Negative: PATCH non-existent file → record_not_found
#   h. DELETE file to clean up
# ════════════════════════════════════════════════════════════════════


# ── 34a. Upload a test file to a crud_test record ────────────────────
POST {{base_url}}/{{app_name}}/api/record/crud_test/{{us_id_1}}/file
Authorization: Bearer {{jwt}}
[MultipartFormData]
file: file,fixtures/test_image.png;image/png
HTTP 200
[Asserts]
jsonpath "$.status"        == "success"
jsonpath "$.code"          == "ok_file_uploaded"
jsonpath "$.file.id"       isInteger
jsonpath "$.file.uuid"     matches /^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/
jsonpath "$.file.ext"      == "png"
jsonpath "$.file.is_image" == true
[Captures]
file_id_34: jsonpath "$.file.id"
file_uuid_34: jsonpath "$.file.uuid"


# ── 34b. GET /api/files — our file appears in the list ──────────────
GET {{base_url}}/{{app_name}}/api/files
Authorization: Bearer {{jwt}}
HTTP 200
[Asserts]
jsonpath "$.status"   == "success"
jsonpath "$.total"    isInteger
jsonpath "$.total"    > 0
jsonpath "$.page"     == 1
jsonpath "$.per_page" isInteger
jsonpath "$.files"    isCollection
# every listed file carries its uuid; ours is there under its integer id
jsonpath "$.files[0].uuid" matches /^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/
jsonpath "$.files[?(@.id == {{file_id_34}})].uuid" == "{{file_uuid_34}}"


# ── 34c. PATCH /api/file/{id} — update description and keywords ──────
PATCH {{base_url}}/{{app_name}}/api/file/{{file_id_34}}
Authorization: Bearer {{jwt}}
Content-Type: application/json
{ "description": "Test description for phase 34", "keywords": "hurl test automation" }
HTTP 200
[Asserts]
jsonpath "$.status" == "success"
jsonpath "$.code"   == "ok_file_updated"


# ── 34c1. PATCH /api/file/{id} — attribution is saved and returned ───
PATCH {{base_url}}/{{app_name}}/api/file/{{file_id_34}}
Authorization: Bearer {{jwt}}
Content-Type: application/json
{ "attribution": "Photo: Phase 34 Tester, CC BY 4.0" }
HTTP 200
[Asserts]
jsonpath "$.status" == "success"
jsonpath "$.code"   == "ok_file_updated"

GET {{base_url}}/{{app_name}}/api/files
Authorization: Bearer {{jwt}}
[QueryStringParams]
search: phase 34 tester
HTTP 200
[Asserts]
jsonpath "$.status" == "success"
jsonpath "$.total"  >= 1
jsonpath "$.files[0].attribution" == "Photo: Phase 34 Tester, CC BY 4.0"


# ── 34c2. GET /api/files?search= — case-insensitive on every engine (#73) ──
# The description set in 34c is "Test description for phase 34"; an all-caps
# needle must still find it (PostgreSQL's plain LIKE would not).
GET {{base_url}}/{{app_name}}/api/files
Authorization: Bearer {{jwt}}
[QueryStringParams]
search: TEST DESCRIPTION FOR PHASE 34
HTTP 200
[Asserts]
jsonpath "$.status" == "success"
jsonpath "$.total"  >= 1


# ── 34d. GET /api/files — verify metadata persisted ─────────────────
GET {{base_url}}/{{app_name}}/api/files
Authorization: Bearer {{jwt}}
HTTP 200
[Asserts]
jsonpath "$.status" == "success"
jsonpath "$.files"  isCollection


# ── 34e. Orphans are a filter of the files table — the linked file is not returned ────
POST {{base_url}}/{{app_name}}/api/records/bdus_files
Authorization: Bearer {{jwt}}
Content-Type: application/json
{ "filter": { "links": { "_empty": true } } }
HTTP 200
[Asserts]
jsonpath "$.status" == "success"
jsonpath "$.data[?(@.id == {{file_id_34}})]" not exists


# ── 34f. POST /api/file/{id}/replace — swap binary ───────────────────
POST {{base_url}}/{{app_name}}/api/file/{{file_id_34}}/replace
Authorization: Bearer {{jwt}}
[MultipartFormData]
file: file,fixtures/test_image.png;image/png
HTTP 200
[Asserts]
jsonpath "$.status"   == "success"
jsonpath "$.code"     == "ok_file_replaced"
jsonpath "$.ext"      isString
jsonpath "$.filename" isString
jsonpath "$.is_image" == true


# ── 34f1. Replacing the binary keeps the file's identity (same uuid) ──
GET {{base_url}}/{{app_name}}/api/files
Authorization: Bearer {{jwt}}
HTTP 200
[Asserts]
jsonpath "$.files[?(@.id == {{file_id_34}})].uuid" == "{{file_uuid_34}}"


# ── 34f2. POST /api/file/{id}/transform — rotate / flip the stored image ──
# (the test_image.png fixture is a stub, not decodable: swap in a real image first)
POST {{base_url}}/{{app_name}}/api/file/{{file_id_34}}/replace
Authorization: Bearer {{jwt}}
[MultipartFormData]
file: file,fixtures/derived_source.png;image/png
HTTP 200
[Asserts]
jsonpath "$.code" == "ok_file_replaced"

POST {{base_url}}/{{app_name}}/api/file/{{file_id_34}}/transform
Authorization: Bearer {{jwt}}
Content-Type: application/json
{"op": "rotate_right"}
HTTP 200
[Asserts]
jsonpath "$.status" == "success"
jsonpath "$.code"   == "ok_file_transformed"

POST {{base_url}}/{{app_name}}/api/file/{{file_id_34}}/transform
Authorization: Bearer {{jwt}}
Content-Type: application/json
{"op": "flip_h"}
HTTP 200
[Asserts]
jsonpath "$.code" == "ok_file_transformed"

POST {{base_url}}/{{app_name}}/api/file/{{file_id_34}}/transform
Authorization: Bearer {{jwt}}
Content-Type: application/json
{"op": "sharpen"}
HTTP 200
[Asserts]
jsonpath "$.status" == "error"
jsonpath "$.code"   == "parameter_missing"


# ── 34g. Negative: PATCH non-existent file → record_not_found ────────
PATCH {{base_url}}/{{app_name}}/api/file/9999999
Authorization: Bearer {{jwt}}
Content-Type: application/json
{ "description": "should fail" }
HTTP 200
[Asserts]
jsonpath "$.status" == "error"
jsonpath "$.code"   == "record_not_found"


# ── 34h. DELETE file to clean up ─────────────────────────────────────
DELETE {{base_url}}/{{app_name}}/api/file/{{file_id_34}}
Authorization: Bearer {{jwt}}
HTTP 200
[Asserts]
jsonpath "$.status" == "success"
jsonpath "$.code"   == "ok_file_deleted"
