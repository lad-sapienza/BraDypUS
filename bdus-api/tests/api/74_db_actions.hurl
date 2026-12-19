# ════════════════════════════════════════════════════════════════════
# Phase 74 — Database actions: registry (M066)
#
# GET /api/config/db-actions, GET /api/config/db-actions/functions,
# POST /api/config/db-actions, PUT|DELETE /api/config/db-action/{id},
# GET /api/db-actions, POST /api/db-action/{id}/preview|run, GET /api/db-actions/log.
# SQLite has no functions and the test databases have none that fit, so a
# registration is always refused here: the round trip with real functions is
# in PHPUnit (DbActionCatalogTest, DbActionRegistryTest).
# ════════════════════════════════════════════════════════════════════

GET {{base_url}}/{{app_name}}/api/config/db-actions
Authorization: Bearer {{jwt}}
HTTP 200
[Asserts]
jsonpath "$.status" == "success"
jsonpath "$.supported" isBoolean
jsonpath "$.actions" count == 0

GET {{base_url}}/{{app_name}}/api/config/db-actions/functions
Authorization: Bearer {{jwt}}
HTTP 200
[Asserts]
jsonpath "$.status" == "success"
jsonpath "$.functions" isCollection

POST {{base_url}}/{{app_name}}/api/config/db-actions
Authorization: Bearer {{jwt}}
Content-Type: application/json
{ "fn": "p74_no_such_function", "label": "p74", "tb": "crud_test", "scope": "record" }
HTTP 200
[Asserts]
jsonpath "$.status" == "error"
jsonpath "$.code" matches "^(engine_not_supported|function_missing)$"

DELETE {{base_url}}/{{app_name}}/api/config/db-action/999
Authorization: Bearer {{jwt}}
HTTP 200
[Asserts]
jsonpath "$.code" == "db_action_not_found"

# ── Running: nothing is registered ──────────────────────────────────
GET {{base_url}}/{{app_name}}/api/db-actions?tb=crud_test
Authorization: Bearer {{jwt}}
HTTP 200
[Asserts]
jsonpath "$.status" == "success"
jsonpath "$.actions" count == 0

POST {{base_url}}/{{app_name}}/api/db-action/999/run
Authorization: Bearer {{jwt}}
Content-Type: application/json
{ "id": 1 }
HTTP 200
[Asserts]
jsonpath "$.code" matches "^(engine_not_supported|db_action_not_found)$"

POST {{base_url}}/{{app_name}}/api/db-action/999/preview
Authorization: Bearer {{jwt}}
Content-Type: application/json
{ "search": { "search_type": "all" } }
HTTP 200
[Asserts]
jsonpath "$.code" matches "^(engine_not_supported|db_action_not_found)$"

POST {{base_url}}/{{app_name}}/api/db-action/999/run
Authorization: Bearer {{jwt}}
Content-Type: application/json
{ "search": { "search_type": "all" }, "expected_count": 1 }
HTTP 200
[Asserts]
jsonpath "$.code" matches "^(engine_not_supported|db_action_not_found)$"

GET {{base_url}}/{{app_name}}/api/db-actions/log
Authorization: Bearer {{jwt}}
HTTP 200
[Asserts]
jsonpath "$.status" == "success"
jsonpath "$.total" == 0

GET {{base_url}}/{{app_name}}/api/config/db-actions
HTTP 401
