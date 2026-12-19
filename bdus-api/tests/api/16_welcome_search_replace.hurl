# ════════════════════════════════════════════════════════════════════
# Phase 16 — Welcome text + Search & Replace
#
# Routes:
#   GET  /api/welcome                          read welcome Markdown
#   PUT  /api/welcome                          save welcome Markdown (admin)
#   GET  /api/search-replace/tables            list tables (admin)
#   GET  /api/search-replace/{tb}/fields       list text fields for table (admin)
#   POST /api/search-replace                   bulk REPLACE() on a field (admin),
#                                             with a version of every changed record
#
# Prerequisites:
#   - Table "us" exists (from phase 3) with text fields: sigla, interpretazione, periodo
#   - At least one "us" record exists (from phase 4: us_id_1, us_id_2)
# ════════════════════════════════════════════════════════════════════


# ── 16a. GET welcome — returns initial seeded text ───────────────────
GET {{base_url}}/{{app_name}}/api/welcome
Authorization: Bearer {{jwt}}
HTTP 200
[Asserts]
jsonpath "$.content" isString


# ── 16b. PUT welcome — save new content ──────────────────────────────
PUT {{base_url}}/{{app_name}}/api/welcome
Authorization: Bearer {{jwt}}
Content-Type: application/json
{
  "content": "# Test Welcome\n\nThis is the updated dashboard text for the automated test."
}
HTTP 200
[Asserts]
jsonpath "$.status" == "success"
jsonpath "$.code"   == "ok_save"


# ── 16c. GET welcome — content must match what we just saved ─────────
GET {{base_url}}/{{app_name}}/api/welcome
Authorization: Bearer {{jwt}}
HTTP 200
[Asserts]
jsonpath "$.status"  == "success"
jsonpath "$.content" == "# Test Welcome\n\nThis is the updated dashboard text for the automated test."


# ── 16d. PUT welcome — PHP tags must be stripped ─────────────────────
PUT {{base_url}}/{{app_name}}/api/welcome
Authorization: Bearer {{jwt}}
Content-Type: application/json
{
  "content": "Safe text <?php echo 'evil'; ?> more text"
}
HTTP 200
[Asserts]
jsonpath "$.status" == "success"


# ── 16e. Verify PHP tags were stripped from stored content ────────────
GET {{base_url}}/{{app_name}}/api/welcome
Authorization: Bearer {{jwt}}
HTTP 200
[Asserts]
# The response body should not contain PHP opening tags (raw string check)
jsonpath "$.content" not contains "<?php"
jsonpath "$.content" not contains "<?"


# ── 16f. GET search-replace tables ───────────────────────────────────
GET {{base_url}}/{{app_name}}/api/search-replace/tables
Authorization: Bearer {{jwt}}
HTTP 200
[Asserts]
jsonpath "$.status"  == "success"
jsonpath "$.tables"  isCollection
# The tables created in phase 3 must be listed
jsonpath "$.tables[*].name" contains "us"
jsonpath "$.tables[*].name" contains "siti"


# ── 16g. Table list row shape ─────────────────────────────────────────
GET {{base_url}}/{{app_name}}/api/search-replace/tables
Authorization: Bearer {{jwt}}
HTTP 200
[Asserts]
jsonpath "$.tables[0].name"  isString
jsonpath "$.tables[0].label" isString


# ── 16h. GET fields for table "us" ────────────────────────────────────
GET {{base_url}}/{{app_name}}/api/search-replace/crud_test/fields
Authorization: Bearer {{jwt}}
HTTP 200
[Asserts]
jsonpath "$.status"  == "success"
jsonpath "$.fields"  isCollection
# sigla, periodo, tipo are type=text — all included; long_text is excluded
jsonpath "$.fields[*].name" contains "sigla"
jsonpath "$.fields[*].name" contains "tipo"
jsonpath "$.fields[*].name" contains "periodo"


# ── 16i. Field list row shape ─────────────────────────────────────────
GET {{base_url}}/{{app_name}}/api/search-replace/crud_test/fields
Authorization: Bearer {{jwt}}
HTTP 200
[Asserts]
jsonpath "$.fields[0].name"  isString
jsonpath "$.fields[0].label" isString


# ── 16j. GET fields for non-existent table → empty field list ─────────
# The controller does not error on unknown tables; it returns an empty list
# (same as a table with no text fields).
GET {{base_url}}/{{app_name}}/api/search-replace/no_such_table/fields
Authorization: Bearer {{jwt}}
HTTP 200
[Asserts]
jsonpath "$.status" == "success"
jsonpath "$.fields" count == 0


# ── 16k. POST search-replace — bulk replace in crud_test.sigla ───────
# Phase 11 created VH001. Rename "VH" → "VX" to test the endpoint
# with a real match while leaving IMP* records intact for phase 18.
POST {{base_url}}/{{app_name}}/api/search-replace
Authorization: Bearer {{jwt}}
Content-Type: application/json
{
  "tb": "crud_test",
  "fld":     "sigla",
  "search":  "VH",
  "replace": "VX"
}
HTTP 200
[Asserts]
jsonpath "$.status"   == "success"
jsonpath "$.code"     == "ok_search_replace"
jsonpath "$.affected" isInteger


# ── 16k2. A replaced record keeps its earlier state in its history ────
POST {{base_url}}/{{app_name}}/api/record/crud_test
Authorization: Bearer {{jwt}}
Content-Type: application/json
{
  "core": { "sigla": "SR901", "descrizione": "Search and replace history", "periodo": "Età moderna" },
  "plugins": {}
}
HTTP 200
[Asserts]
jsonpath "$.status" == "success"
[Captures]
sr_id: jsonpath "$.id"

POST {{base_url}}/{{app_name}}/api/search-replace
Authorization: Bearer {{jwt}}
Content-Type: application/json
{
  "tb": "crud_test",
  "fld": "sigla",
  "search": "SR901",
  "replace": "SR902"
}
HTTP 200
[Asserts]
jsonpath "$.status"   == "success"
jsonpath "$.affected" == 1

GET {{base_url}}/{{app_name}}/api/record/crud_test/{{sr_id}}/versions
Authorization: Bearer {{jwt}}
HTTP 200
[Asserts]
jsonpath "$.versions" count == 2
jsonpath "$.versions[0].operation" == "update"
[Captures]
sr_version: jsonpath "$.versions[0].id"

GET {{base_url}}/{{app_name}}/api/version/{{sr_version}}
Authorization: Bearer {{jwt}}
HTTP 200
[Asserts]
jsonpath "$.version.content.core.sigla" == "SR901"
jsonpath "$.current.core.sigla"         == "SR902"


# ── 16k3. Nothing matches → nothing changes, no new version ──────────
POST {{base_url}}/{{app_name}}/api/search-replace
Authorization: Bearer {{jwt}}
Content-Type: application/json
{
  "tb": "crud_test",
  "fld": "sigla",
  "search": "SR901",
  "replace": "SR903"
}
HTTP 200
[Asserts]
jsonpath "$.affected" == 0

GET {{base_url}}/{{app_name}}/api/record/crud_test/{{sr_id}}/versions
Authorization: Bearer {{jwt}}
HTTP 200
[Asserts]
jsonpath "$.versions" count == 2


# ── 16k4-neg. The id cannot be replaced ──────────────────────────────
POST {{base_url}}/{{app_name}}/api/search-replace
Authorization: Bearer {{jwt}}
Content-Type: application/json
{
  "tb": "crud_test",
  "fld": "id",
  "search": "1",
  "replace": "2"
}
HTTP 200
[Asserts]
jsonpath "$.status" == "error"
jsonpath "$.code"   == "field_not_replaceable"

DELETE {{base_url}}/{{app_name}}/api/record/crud_test/{{sr_id}}
Authorization: Bearer {{jwt}}
HTTP 200
[Asserts]
jsonpath "$.status" == "success"


# ── 16l-neg. POST search-replace — unknown table → error ─────────────
POST {{base_url}}/{{app_name}}/api/search-replace
Authorization: Bearer {{jwt}}
Content-Type: application/json
{
  "tb":     "no_such_table",
  "fld":    "name",
  "search": "x"
}
HTTP 200
[Asserts]
jsonpath "$.status" == "error"
jsonpath "$.code"   == "not_enough_privilege"


# ── 16m-neg. POST search-replace — unknown field → error ─────────────
POST {{base_url}}/{{app_name}}/api/search-replace
Authorization: Bearer {{jwt}}
Content-Type: application/json
{
  "tb": "crud_test",
  "fld":    "injected_col; DROP TABLE us;--",
  "search": "x"
}
HTTP 200
[Asserts]
jsonpath "$.status" == "error"
jsonpath "$.code"   == "not_enough_privilege"


# ── 16n-neg. POST search-replace — missing search → error ────────────
POST {{base_url}}/{{app_name}}/api/search-replace
Authorization: Bearer {{jwt}}
Content-Type: application/json
{
  "tb": "crud_test",
  "fld": "sigla"
}
HTTP 200
[Asserts]
jsonpath "$.status" == "error"
jsonpath "$.code"   == "parameter_missing"
