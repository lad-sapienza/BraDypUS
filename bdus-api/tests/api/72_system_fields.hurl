# ════════════════════════════════════════════════════════════════════
# Phase 72 — System fields (`auto`): created_at, updated_at, updated_by
#
# POST /api/config/table/{tb}/system-fields adds the fields; the server then
# writes them on every save, whatever the client sends (they are read-only),
# and the record carries the name of the user for updated_by.
# ════════════════════════════════════════════════════════════════════

# ── 72a. Add the system fields to crud_test ─────────────────────
POST {{base_url}}/{{app_name}}/api/config/table/crud_test/system-fields
Authorization: Bearer {{jwt}}
HTTP 200
[Asserts]
jsonpath "$.status" == "success"
jsonpath "$.added"  count == 3


# ── 72b. Idempotent: a second call adds nothing ─────────────────
POST {{base_url}}/{{app_name}}/api/config/table/crud_test/system-fields
Authorization: Bearer {{jwt}}
HTTP 200
[Asserts]
jsonpath "$.status" == "success"
jsonpath "$.added"  count == 0


# ── 72c. Create with forged values: the server's win ───────────
POST {{base_url}}/{{app_name}}/api/record/crud_test
Authorization: Bearer {{jwt}}
Content-Type: application/json
{
  "core": {
    "sigla": "T971",
    "created_at": "1999-01-01 00:00:00",
    "updated_at": "1999-01-01 00:00:00",
    "updated_by": 99999
  },
  "plugins": {}
}
HTTP 200
[Asserts]
jsonpath "$.status" == "success"
[Captures]
sys_id: jsonpath "$.id"

GET {{base_url}}/{{app_name}}/api/record/crud_test/{{sys_id}}
Authorization: Bearer {{jwt}}
HTTP 200
[Asserts]
jsonpath "$.core.created_at.val" matches /^20\d\d-\d\d-\d\d \d\d:\d\d:\d\d$/
jsonpath "$.core.updated_at.val" matches /^20\d\d-\d\d-\d\d \d\d:\d\d:\d\d$/
jsonpath "$.core.updated_by.val" != 99999
jsonpath "$.core.updated_by.val_label" isString
jsonpath "$.schema.fields[?(@.name=='created_at')].readonly" == true
[Captures]
created_before: jsonpath "$.core.created_at.val"


# ── 72d. Update with forged created_at: it stays ───────────────
POST {{base_url}}/{{app_name}}/api/record/crud_test
Authorization: Bearer {{jwt}}
Content-Type: application/json
{
  "id": {{sys_id}},
  "core": { "sigla": "T972", "created_at": "1999-01-01 00:00:00" },
  "plugins": {}
}
HTTP 200
[Asserts]
jsonpath "$.status" == "success"

GET {{base_url}}/{{app_name}}/api/record/crud_test/{{sys_id}}
Authorization: Bearer {{jwt}}
HTTP 200
[Asserts]
jsonpath "$.core.sigla.val"      == "T972"
jsonpath "$.core.created_at.val" == "{{created_before}}"
jsonpath "$.core.updated_at.val" matches /^20\d\d-/


# ── 72d-bis. Lists show the user's name next to the stored id ──
GET {{base_url}}/{{app_name}}/api/records/crud_test?filter[sigla][_eq]=T972&fields=id,updated_by&limit=5
Authorization: Bearer {{jwt}}
HTTP 200
[Asserts]
jsonpath "$.status"                == "success"
jsonpath "$.data[0].updated_by"    isInteger
jsonpath "$.data[0]['@updated_by']" isString


# ── 72d-ter. A field of type `user`: integer only, name next to the id ─
POST {{base_url}}/{{app_name}}/api/config/table/crud_test/field
Authorization: Bearer {{jwt}}
Content-Type: application/json
{ "name": "reviewer_id", "label": "Reviewer", "type": "user", "db_type": "TEXT" }
HTTP 200
[Asserts]
jsonpath "$.code" == "user_field_db_type"

POST {{base_url}}/{{app_name}}/api/config/table/crud_test/field
Authorization: Bearer {{jwt}}
Content-Type: application/json
{ "name": "reviewer_id", "label": "Reviewer", "type": "user", "db_type": "INTEGER", "readonly": true }
HTTP 200
[Asserts]
jsonpath "$.status" == "success"

GET {{base_url}}/{{app_name}}/api/records/crud_test/export?format=csv&filter[sigla][_eq]=T972
Authorization: Bearer {{jwt}}
HTTP 200
[Asserts]
body contains "updated_by (name)"
body contains "reviewer_id (name)"

DELETE {{base_url}}/{{app_name}}/api/config/table/crud_test/field/reviewer_id
Authorization: Bearer {{jwt}}
HTTP 200
[Asserts]
jsonpath "$.status" == "success"


# ── 72e. A second field of the same kind is refused ─────────────
POST {{base_url}}/{{app_name}}/api/config/table/crud_test/field
Authorization: Bearer {{jwt}}
Content-Type: application/json
{ "name": "second_date", "label": "Second", "type": "text", "db_type": "TIMESTAMP", "auto": "created_at" }
HTTP 200
[Asserts]
jsonpath "$.status" == "error"
jsonpath "$.code"   == "auto_field_duplicate"


# ── 72f. Clean up: the record, then the three fields ────────────
DELETE {{base_url}}/{{app_name}}/api/record/crud_test/{{sys_id}}
Authorization: Bearer {{jwt}}
HTTP 200
[Asserts]
jsonpath "$.status" == "success"

DELETE {{base_url}}/{{app_name}}/api/config/table/crud_test/field/created_at
Authorization: Bearer {{jwt}}
HTTP 200
[Asserts]
jsonpath "$.status" == "success"

DELETE {{base_url}}/{{app_name}}/api/config/table/crud_test/field/updated_at
Authorization: Bearer {{jwt}}
HTTP 200
[Asserts]
jsonpath "$.status" == "success"

DELETE {{base_url}}/{{app_name}}/api/config/table/crud_test/field/updated_by
Authorization: Bearer {{jwt}}
HTTP 200
[Asserts]
jsonpath "$.status" == "success"
