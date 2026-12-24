# ════════════════════════════════════════════════════════════════════
# Phase 25 — API key management
#
# Routes exercised:
#   GET    /api/api-keys          list keys for current app
#   POST   /api/api-keys          create a new key
#   POST   /api/api-key/{id}/revoke  revoke (deactivate) a key
#   PUT    /api/api-key/{id}      edit label, level, group (immediate)
#   POST   /api/api-key/{id}/disable|enable  switch a key off and on (revoke is final)
#   DELETE /api/api-key/{id}      permanently delete a key
# ════════════════════════════════════════════════════════════════════


# ── 25a. List keys — empty at start ─────────────────────────────────
GET {{base_url}}/{{app_name}}/api/api-keys
Authorization: Bearer {{jwt}}
HTTP 200
[Asserts]
jsonpath "$.status" == "success"
jsonpath "$.keys"   isCollection
jsonpath "$.keys"   isEmpty


# ── 25b. Create a read-only key (privilege 30 = Authorization::READ) ───────────
POST {{base_url}}/{{app_name}}/api/api-keys
Authorization: Bearer {{jwt}}
Content-Type: application/json
{ "label": "CI read key", "privilege": 30 }
HTTP 200
[Asserts]
jsonpath "$.status"       == "success"
jsonpath "$.code"         == "ok_api_key_created"
jsonpath "$.id"           isInteger
jsonpath "$.label"        == "CI read key"
jsonpath "$.key"          isString
jsonpath "$.key"          matches /^[a-f0-9]{64}$/
[Captures]
api_key_id: jsonpath "$.id"


# ── 25c. Key appears in list ─────────────────────────────────────────
GET {{base_url}}/{{app_name}}/api/api-keys
Authorization: Bearer {{jwt}}
HTTP 200
[Asserts]
jsonpath "$.keys"            count == 1
jsonpath "$.keys[0].id"      == {{api_key_id}}
jsonpath "$.keys[0].label"   == "CI read key"
jsonpath "$.keys[0].privilege" == 30
# Raw key must never be returned in the listing
jsonpath "$.keys[0].key_hash" not exists


# ── 25d. Create an edit-privilege key (privilege 25 = Authorization::CREATE) ───
POST {{base_url}}/{{app_name}}/api/api-keys
Authorization: Bearer {{jwt}}
Content-Type: application/json
{ "label": "CI edit key", "privilege": 25 }
HTTP 200
[Asserts]
jsonpath "$.status" == "success"
jsonpath "$.code"   == "ok_api_key_created"
[Captures]
api_key_id2: jsonpath "$.id"
api_key_raw: jsonpath "$.key"


# ── 25e. Two keys in list ────────────────────────────────────────────
GET {{base_url}}/{{app_name}}/api/api-keys
Authorization: Bearer {{jwt}}
HTTP 200
[Asserts]
jsonpath "$.keys" count == 2


# ── 25e-bis. Regression test for issue #56 ────────────────────────────
# API-key auth has no human identity (Auth\CurrentUser::id() == 0), but
# `creator` is a nullable FK to bdus_users(id) — writing the literal 0
# (never a valid user id) used to violate the FK constraint on every
# INSERT made via an API key, on any table, failing with a generic
# "Database error" (HTTP 200, status: error). Use the raw key captured
# above as a real Bearer token against a real Manage/Alter-created table
# (siti — crud_test no longer exists at this point, dropped in phase 10)
# — the in-memory PHPUnit fixture tables have no such FK, so only an
# end-to-end request against a real app can catch this.
POST {{base_url}}/{{app_name}}/api/record/siti
Authorization: Bearer {{api_key_raw}}
Content-Type: application/json
{ "core": { "nome": "Inserted via API key (issue #56 regression)" }, "plugins": {} }
HTTP 200
[Asserts]
jsonpath "$.status" == "success"
jsonpath "$.code"   == "success_created"
jsonpath "$.id"     isInteger


# ── 25f. Revoke the first key ────────────────────────────────────────
POST {{base_url}}/{{app_name}}/api/api-key/{{api_key_id}}/revoke
Authorization: Bearer {{jwt}}
HTTP 200
[Asserts]
jsonpath "$.status" == "success"
jsonpath "$.code"   == "ok_api_key_revoked"


# ── 25g. Still two keys; first key no longer active ─────────────────
GET {{base_url}}/{{app_name}}/api/api-keys
Authorization: Bearer {{jwt}}
HTTP 200
[Asserts]
jsonpath "$.keys" count == 2


# ── 25h. Delete the first key ───────────────────────────────────────
DELETE {{base_url}}/{{app_name}}/api/api-key/{{api_key_id}}
Authorization: Bearer {{jwt}}
HTTP 200
[Asserts]
jsonpath "$.status" == "success"
jsonpath "$.code"   == "ok_api_key_deleted"


# ── 25i. The second key wrote a record (25e-bis): the history names it ─
DELETE {{base_url}}/{{app_name}}/api/api-key/{{api_key_id2}}
Authorization: Bearer {{jwt}}
HTTP 200
[Asserts]
jsonpath "$.status" == "error"
jsonpath "$.code"   == "api_key_has_history"


# ── 25i-bis. It can still be revoked ─────────────────────────────────
POST {{base_url}}/{{app_name}}/api/api-key/{{api_key_id2}}/revoke
Authorization: Bearer {{jwt}}
HTTP 200
[Asserts]
jsonpath "$.code" == "ok_api_key_revoked"


# ── 25j. Only the key with history is left ───────────────────────────
GET {{base_url}}/{{app_name}}/api/api-keys
Authorization: Bearer {{jwt}}
HTTP 200
[Asserts]
jsonpath "$.keys" count == 1
jsonpath "$.keys[0].id" == {{api_key_id2}}


# ── 25j-bis. The history shows the label of the key ──────────────────
GET {{base_url}}/{{app_name}}/api/history?user=CI%20edit
Authorization: Bearer {{jwt}}
HTTP 200
[Asserts]
jsonpath "$.total" >= 1
jsonpath "$.data[0].author" == "CI edit key"
jsonpath "$.data[0].author_is_key" == true


# ── 25k. Missing label → parameter_missing ──────────────────────────
POST {{base_url}}/{{app_name}}/api/api-keys
Authorization: Bearer {{jwt}}
Content-Type: application/json
{ "privilege": "read" }
HTTP 200
[Asserts]
jsonpath "$.status" == "error"
jsonpath "$.code"   == "parameter_missing"


# ── 25l. Delete non-existent key → idempotent success ───────────────
# deleteRow does not check affected rows — delete is always successful
DELETE {{base_url}}/{{app_name}}/api/api-key/999999
Authorization: Bearer {{jwt}}
HTTP 200
[Asserts]
jsonpath "$.status" == "success"
jsonpath "$.code"   == "ok_api_key_deleted"


# ── 25m. Edit, disable and enable a key without recreating it ───────
# A reader key cannot even list keys; the keys endpoints are the probe because
# they need no data and change none.
POST {{base_url}}/{{app_name}}/api/api-keys
Authorization: Bearer {{jwt}}
Content-Type: application/json
{ "label": "to be edited", "privilege": 30 }
HTTP 200
[Captures]
ek_id: jsonpath "$.id"
ek_raw: jsonpath "$.key"

GET {{base_url}}/{{app_name}}/api/api-keys
Authorization: Bearer {{ek_raw}}
HTTP 403
[Asserts]
jsonpath "$.code" == "not_enough_privilege"

# the same secret, promoted: the next request already sees the new level
PUT {{base_url}}/{{app_name}}/api/api-key/{{ek_id}}
Authorization: Bearer {{jwt}}
Content-Type: application/json
{ "privilege": 10, "label": "promoted" }
HTTP 200
[Asserts]
jsonpath "$.status"    == "success"
jsonpath "$.code"      == "ok_api_key_updated"
jsonpath "$.privilege" == 10
jsonpath "$.label"     == "promoted"

GET {{base_url}}/{{app_name}}/api/api-keys
Authorization: Bearer {{ek_raw}}
HTTP 200
[Asserts]
jsonpath "$.status" == "success"

# switched off: refused as unauthenticated; switched on: back, same secret
POST {{base_url}}/{{app_name}}/api/api-key/{{ek_id}}/disable
Authorization: Bearer {{jwt}}
HTTP 200
[Asserts]
jsonpath "$.code" == "ok_api_key_disabled"

GET {{base_url}}/{{app_name}}/api/api-keys
Authorization: Bearer {{ek_raw}}
HTTP 401

GET {{base_url}}/{{app_name}}/api/api-keys
Authorization: Bearer {{jwt}}
HTTP 200
[Asserts]
jsonpath "$.keys[?(@.id=={{ek_id}})].is_disabled" == true
jsonpath "$.keys[?(@.id=={{ek_id}})].is_active" == false

POST {{base_url}}/{{app_name}}/api/api-key/{{ek_id}}/enable
Authorization: Bearer {{jwt}}
HTTP 200
[Asserts]
jsonpath "$.code" == "ok_api_key_enabled"

GET {{base_url}}/{{app_name}}/api/api-keys
Authorization: Bearer {{ek_raw}}
HTTP 200

# an edit follows the rules of creation: Enter needs a group, an unknown group is refused
PUT {{base_url}}/{{app_name}}/api/api-key/{{ek_id}}
Authorization: Bearer {{jwt}}
Content-Type: application/json
{ "privilege": 39 }
HTTP 200
[Asserts]
jsonpath "$.code" == "group_required"

PUT {{base_url}}/{{app_name}}/api/api-key/{{ek_id}}
Authorization: Bearer {{jwt}}
Content-Type: application/json
{ "group_id": 999999 }
HTTP 200
[Asserts]
jsonpath "$.code" == "group_not_found"

PUT {{base_url}}/{{app_name}}/api/api-key/999999
Authorization: Bearer {{jwt}}
Content-Type: application/json
{ "label": "ghost" }
HTTP 200
[Asserts]
jsonpath "$.code" == "not_found"

# revoking is final: a revoked key can be neither enabled nor edited
POST {{base_url}}/{{app_name}}/api/api-key/{{ek_id}}/revoke
Authorization: Bearer {{jwt}}
HTTP 200

POST {{base_url}}/{{app_name}}/api/api-key/{{ek_id}}/enable
Authorization: Bearer {{jwt}}
HTTP 200
[Asserts]
jsonpath "$.code" == "api_key_revoked"

PUT {{base_url}}/{{app_name}}/api/api-key/{{ek_id}}
Authorization: Bearer {{jwt}}
Content-Type: application/json
{ "label": "revived?" }
HTTP 200
[Asserts]
jsonpath "$.code" == "api_key_revoked"

GET {{base_url}}/{{app_name}}/api/api-keys
Authorization: Bearer {{ek_raw}}
HTTP 401

DELETE {{base_url}}/{{app_name}}/api/api-key/{{ek_id}}
Authorization: Bearer {{jwt}}
HTTP 200


# ── 25z. Keys scoped by a group (#78) ────────────────────────────────
# A tier-39 key has no access of its own: it needs a group.
POST {{base_url}}/{{app_name}}/api/api-keys
Authorization: Bearer {{jwt}}
Content-Type: application/json
{ "label": "scoped, no group", "privilege": 39 }
HTTP 200
[Asserts]
jsonpath "$.status" == "error"
jsonpath "$.code"   == "group_required"


POST {{base_url}}/{{app_name}}/api/api-keys
Authorization: Bearer {{jwt}}
Content-Type: application/json
{ "label": "scoped, ghost group", "privilege": 39, "group_id": 999999 }
HTTP 200
[Asserts]
jsonpath "$.status" == "error"
jsonpath "$.code"   == "group_not_found"
