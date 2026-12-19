# ════════════════════════════════════════════════════════════════════
# Phase 32 — Duplicate record
#
# Tests POST /api/record/{tb}/{id}/duplicate
#
# Uses us_id_1 (crud_test record T001) created in phase 4.
# Verifies:
#   - happy path: returns success + new id (integer, > 0)
#   - can_add flag present in getRecord metadata
#   - error for unknown table
#   - error for nonexistent record id
# ════════════════════════════════════════════════════════════════════


# ── 32a. Verify can_add is exposed in getRecord metadata ─────────
GET {{base_url}}/{{app_name}}/api/record/crud_test/{{us_id_1}}
Authorization: Bearer {{jwt}}
HTTP 200
[Asserts]
jsonpath "$.status"              == "success"
jsonpath "$.metadata.can_add"   == true
jsonpath "$.metadata.can_duplicate" == true


# ── 32b. Duplicate record — happy path ──────────────────────────
POST {{base_url}}/{{app_name}}/api/record/crud_test/{{us_id_1}}/duplicate
Authorization: Bearer {{jwt}}
HTTP 200
[Asserts]
jsonpath "$.status" == "success"
jsonpath "$.code"   == "success_duplicated"
jsonpath "$.id"     isInteger
jsonpath "$.id"     > 0
[Captures]
dup_id: jsonpath "$.id"


# ── 32c. New record exists and has same sigla as original ────────
GET {{base_url}}/{{app_name}}/api/record/crud_test/{{dup_id}}
Authorization: Bearer {{jwt}}
HTTP 200
[Asserts]
jsonpath "$.status"           == "success"
jsonpath "$.core.sigla.val"   == "T001"


# ── 32d. Error — unknown table ───────────────────────────────────
POST {{base_url}}/{{app_name}}/api/record/nonexistent_table/1/duplicate
Authorization: Bearer {{jwt}}
HTTP 200
[Asserts]
jsonpath "$.status" == "error"
jsonpath "$.code"   == "not_enough_privilege"


# ── 32e. Error — record not found ───────────────────────────────
POST {{base_url}}/{{app_name}}/api/record/crud_test/999999/duplicate
Authorization: Bearer {{jwt}}
HTTP 200
[Asserts]
jsonpath "$.status" == "error"
jsonpath "$.code"   == "record_not_found"


# ── 32e-1. Switch duplication off for the table ─────────────────
# setTable() replaces the whole entry: repeat every flag set in phase 03, or later phases lose them.
PUT {{base_url}}/{{app_name}}/api/config/table/crud_test
Authorization: Bearer {{jwt}}
Content-Type: application/json
{
  "name": "crud_test", "label": "CRUD Test", "is_plugin": "0",
  "order": "sigla", "id_field": "sigla", "preview": ["sigla"],
  "rs": "sigla", "geodata": 1, "zotero": 1, "plugin": ["crud_test_plg"],
  "no_duplicate": 1
}
HTTP 200
[Asserts]
jsonpath "$.status" == "success"


# ── 32e-2. Button flag is off and the API refuses ───────────────
GET {{base_url}}/{{app_name}}/api/record/crud_test/{{us_id_1}}
Authorization: Bearer {{jwt}}
HTTP 200
[Asserts]
jsonpath "$.metadata.can_add"       == true
jsonpath "$.metadata.can_duplicate" == false


POST {{base_url}}/{{app_name}}/api/record/crud_test/{{us_id_1}}/duplicate
Authorization: Bearer {{jwt}}
HTTP 200
[Asserts]
jsonpath "$.status" == "error"
jsonpath "$.code"   == "duplicate_not_allowed"


# ── 32e-3. Switch it back on ────────────────────────────────────
PUT {{base_url}}/{{app_name}}/api/config/table/crud_test
Authorization: Bearer {{jwt}}
Content-Type: application/json
{
  "name": "crud_test", "label": "CRUD Test", "is_plugin": "0",
  "order": "sigla", "id_field": "sigla", "preview": ["sigla"],
  "rs": "sigla", "geodata": 1, "zotero": 1, "plugin": ["crud_test_plg"],
  "no_duplicate": 0
}
HTTP 200
[Asserts]
jsonpath "$.status" == "success"


GET {{base_url}}/{{app_name}}/api/record/crud_test/{{us_id_1}}
Authorization: Bearer {{jwt}}
HTTP 200
[Asserts]
jsonpath "$.metadata.can_duplicate" == true


# ── 32f. Clean up the duplicate ─────────────────────────────────
DELETE {{base_url}}/{{app_name}}/api/record/crud_test/{{dup_id}}
Authorization: Bearer {{jwt}}
HTTP 200
[Asserts]
jsonpath "$.status" == "success"
