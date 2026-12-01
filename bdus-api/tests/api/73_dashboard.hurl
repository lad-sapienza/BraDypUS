# ════════════════════════════════════════════════════════════════════
# Phase 73 — Dashboard blocks (M064)
#
# GET /api/dashboard (composed list, no data), GET /api/dashboard/blocks,
# POST /api/dashboard/blocks, PUT|DELETE /api/dashboard/blocks/{id},
# GET /api/dashboard/blocks/{id}/data, PUT /api/dashboard/order,
# PUT /api/dashboard/mine, POST /api/dashboard/materialise.
# Needs crud_test (phase 03) and runs before the cleanup phase.
# ════════════════════════════════════════════════════════════════════

# ── 73a. Nobody has edited it: the generated default dashboard ───────
GET {{base_url}}/{{app_name}}/api/dashboard
Authorization: Bearer {{jwt}}
HTTP 200
[Asserts]
jsonpath "$.status" == "success"
jsonpath "$.defaults" == true
jsonpath "$.blocks[0].id" == "default:text"
jsonpath "$.blocks[0].type" == "text"
jsonpath "$.blocks[1].type" == "link"

# ── 73b. A saved query to point blocks at ───────────────────────────
POST {{base_url}}/{{app_name}}/api/saved-queries
Authorization: Bearer {{jwt}}
Content-Type: application/json
{ "name": "p73 all crud_test", "tb": "crud_test", "query": { "search_type": "all" } }
HTTP 200
[Captures]
q73: jsonpath "$.query.id"

# ── 73c. First project block materialises the defaults ───────────────
POST {{base_url}}/{{app_name}}/api/dashboard/blocks
Authorization: Bearer {{jwt}}
Content-Type: application/json
{ "scope": "project", "type": "query_count", "lock_mode": "locked",
  "config": { "title": "How many", "query_id": {{q73}}, "thresholds": { "warn_above": 0 } } }
HTTP 200
[Asserts]
jsonpath "$.status" == "success"
jsonpath "$.block.id" isInteger
jsonpath "$.block.lock_mode" == "locked"
jsonpath "$.block.config.query_id" == {{q73}}
[Captures]
b73: jsonpath "$.block.id"

GET {{base_url}}/{{app_name}}/api/dashboard
Authorization: Bearer {{jwt}}
HTTP 200
[Asserts]
jsonpath "$.defaults" == false
jsonpath "$.blocks[0].id" isInteger
jsonpath "$.blocks[?(@.id == {{b73}})].type" == "query_count"

# ── 73d. Data of the block ───────────────────────────────────────────
GET {{base_url}}/{{app_name}}/api/dashboard/blocks/{{b73}}/data
Authorization: Bearer {{jwt}}
HTTP 200
[Asserts]
jsonpath "$.status" == "success"
jsonpath "$.available" == true
jsonpath "$.count" isInteger
jsonpath "$.tb" == "crud_test"
jsonpath "$.level" isString

# ── 73e. A list block, rows clamped ──────────────────────────────────
POST {{base_url}}/{{app_name}}/api/dashboard/blocks
Authorization: Bearer {{jwt}}
Content-Type: application/json
{ "scope": "user", "type": "query_list", "config": { "query_id": {{q73}}, "limit": 500 } }
HTTP 200
[Asserts]
jsonpath "$.block.config.limit" == 20
[Captures]
l73: jsonpath "$.block.id"

GET {{base_url}}/{{app_name}}/api/dashboard/blocks/{{l73}}/data
Authorization: Bearer {{jwt}}
HTTP 200
[Asserts]
jsonpath "$.available" == true
jsonpath "$.rows" isCollection
jsonpath "$.columns" isCollection

# ── 73f. Refusals are error codes, not HTTP errors ───────────────────
POST {{base_url}}/{{app_name}}/api/dashboard/blocks
Authorization: Bearer {{jwt}}
Content-Type: application/json
{ "scope": "user", "type": "html", "config": {} }
HTTP 200
[Asserts]
jsonpath "$.status" == "error"
jsonpath "$.code" == "invalid_block_type"

POST {{base_url}}/{{app_name}}/api/dashboard/blocks
Authorization: Bearer {{jwt}}
Content-Type: application/json
{ "scope": "user", "type": "query_count", "config": { "query_id": 99999999 } }
HTTP 200
[Asserts]
jsonpath "$.code" == "query_not_found"

# ── 73g. Update, order, personal choices ─────────────────────────────
PUT {{base_url}}/{{app_name}}/api/dashboard/blocks/{{l73}}
Authorization: Bearer {{jwt}}
Content-Type: application/json
{ "config": { "query_id": {{q73}}, "limit": 3, "title": "Top three" } }
HTTP 200
[Asserts]
jsonpath "$.block.config.limit" == 3
jsonpath "$.block.config.title" == "Top three"

PUT {{base_url}}/{{app_name}}/api/dashboard/order
Authorization: Bearer {{jwt}}
Content-Type: application/json
{ "scope": "user", "ids": [{{l73}}] }
HTTP 200
[Asserts]
jsonpath "$.code" == "ok_save"

PUT {{base_url}}/{{app_name}}/api/dashboard/mine
Authorization: Bearer {{jwt}}
Content-Type: application/json
{ "hidden": [{{b73}}], "order": [{{l73}}] }
HTTP 200
[Asserts]
jsonpath "$.hidden" count == 0
jsonpath "$.order[0]" == {{l73}}

# ── 73h. A deleted query leaves an "unavailable" block, not an error ─
DELETE {{base_url}}/{{app_name}}/api/saved-query/{{q73}}
Authorization: Bearer {{jwt}}
HTTP 200

GET {{base_url}}/{{app_name}}/api/dashboard/blocks/{{b73}}/data
Authorization: Bearer {{jwt}}
HTTP 200
[Asserts]
jsonpath "$.status" == "success"
jsonpath "$.available" == false

# ── 73i. Delete the blocks; the project goes back to rows only ───────
DELETE {{base_url}}/{{app_name}}/api/dashboard/blocks/{{l73}}
Authorization: Bearer {{jwt}}
HTTP 200
[Asserts]
jsonpath "$.code" == "ok_erase"

DELETE {{base_url}}/{{app_name}}/api/dashboard/blocks/{{b73}}
Authorization: Bearer {{jwt}}
HTTP 200

DELETE {{base_url}}/{{app_name}}/api/dashboard/blocks/{{b73}}
Authorization: Bearer {{jwt}}
HTTP 200
[Asserts]
jsonpath "$.code" == "block_not_found"
