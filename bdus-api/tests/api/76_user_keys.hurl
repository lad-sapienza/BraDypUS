# ════════════════════════════════════════════════════════════════════
# Phase 76 — API keys that belong to a user (M069)
#
# What only a real request shows: the Dispatcher's gate for read-only keys,
# the key and the user's session as two separate channels, and that a key
# never obtains a session. Rights in detail: PHPUnit ApiKeyUserTest.
# ════════════════════════════════════════════════════════════════════


# ── 76a. A user of level Enter, in a group that reads and writes siti ──
POST {{base_url}}/{{app_name}}/api/user
Authorization: Bearer {{jwt}}
Content-Type: application/json
{ "name": "G76 Person", "email": "g76@bdus.test", "password": "Person_2026!", "privilege": 39 }
HTTP 200
[Captures]
g76_user: jsonpath "$.id"


POST {{base_url}}/{{app_name}}/api/groups
Authorization: Bearer {{jwt}}
Content-Type: application/json
{ "name": "g76 Writers" }
HTTP 200
[Captures]
g76_group: jsonpath "$.id"


PUT {{base_url}}/{{app_name}}/api/group/{{g76_group}}/rules
Authorization: Bearer {{jwt}}
Content-Type: application/json
{ "rules": [ { "table": "siti", "action": "read" }, { "table": "siti", "action": "create" } ] }
HTTP 200
[Asserts]
jsonpath "$.code" == "rules_saved"


PUT {{base_url}}/{{app_name}}/api/user/{{g76_user}}/groups
Authorization: Bearer {{jwt}}
Content-Type: application/json
{ "group_ids": [ {{g76_group}} ] }
HTTP 200
[Asserts]
jsonpath "$.status" == "success"


# ── 76b. Two keys of that user: read-only by default, and one that writes ──
POST {{base_url}}/{{app_name}}/api/api-keys
Authorization: Bearer {{jwt}}
Content-Type: application/json
{ "label": "g76 read", "user_id": {{g76_user}} }
HTTP 200
[Asserts]
jsonpath "$.read_only" == true
[Captures]
g76_ro: jsonpath "$.key"


POST {{base_url}}/{{app_name}}/api/api-keys
Authorization: Bearer {{jwt}}
Content-Type: application/json
{ "label": "g76 write", "user_id": {{g76_user}}, "read_only": false }
HTTP 200
[Captures]
g76_rw_id: jsonpath "$.id"
g76_rw: jsonpath "$.key"


# ── 76c. The read-only key reads and cannot write ───────────────────
GET {{base_url}}/{{app_name}}/api/records/siti
Authorization: Bearer {{g76_ro}}
HTTP 200


POST {{base_url}}/{{app_name}}/api/record/siti
Authorization: Bearer {{g76_ro}}
Content-Type: application/json
{ "core": { "nome": "g76 refused" }, "plugins": {} }
HTTP 403
[Asserts]
jsonpath "$.code" == "key_read_only"


# ── 76d. The other writes, signed by the user ───────────────────────
POST {{base_url}}/{{app_name}}/api/record/siti
Authorization: Bearer {{g76_rw}}
Content-Type: application/json
{ "core": { "nome": "g76 written" }, "plugins": {} }
HTTP 200
[Asserts]
jsonpath "$.status" == "success"
[Captures]
g76_record: jsonpath "$.id"


GET {{base_url}}/{{app_name}}/api/record/siti/{{g76_record}}/versions
Authorization: Bearer {{jwt}}
HTTP 200
[Asserts]
jsonpath "$.versions[0].userid" == {{g76_user}}


# ── 76e. A key is not a session: it cannot obtain a token ───────────
GET {{base_url}}/{{app_name}}/api/auth/refresh
Authorization: Bearer {{g76_rw}}
HTTP 401


# ── 76f. Revoking the key leaves the person signed in ───────────────
POST {{base_url}}/{{app_name}}/api/auth/login
Content-Type: application/json
{ "email": "g76@bdus.test", "password": "Person_2026!", "app": "{{app_name}}" }
HTTP 200
[Captures]
g76_jwt: jsonpath "$.token"


POST {{base_url}}/{{app_name}}/api/api-key/{{g76_rw_id}}/revoke
Authorization: Bearer {{jwt}}
HTTP 200


GET {{base_url}}/{{app_name}}/api/records/siti
Authorization: Bearer {{g76_rw}}
HTTP 401


GET {{base_url}}/{{app_name}}/api/records/siti
Authorization: Bearer {{g76_jwt}}
HTTP 200


# ── 76g. A user put back to pending: the key stops too ──────────────
POST {{base_url}}/{{app_name}}/api/user
Authorization: Bearer {{jwt}}
Content-Type: application/json
{ "id": {{g76_user}}, "name": "G76 Person", "email": "g76@bdus.test", "privilege": 40 }
HTTP 200
[Asserts]
jsonpath "$.status" == "success"


GET {{base_url}}/{{app_name}}/api/records/siti
Authorization: Bearer {{g76_ro}}
HTTP 401


# ── 76h. Clean up: deleting the user revokes what is left ───────────
DELETE {{base_url}}/{{app_name}}/api/record/siti/{{g76_record}}
Authorization: Bearer {{jwt}}
HTTP 200


DELETE {{base_url}}/{{app_name}}/api/user/{{g76_user}}
Authorization: Bearer {{jwt}}
HTTP 200
[Asserts]
jsonpath "$.code" == "user_deleted"


DELETE {{base_url}}/{{app_name}}/api/group/{{g76_group}}
Authorization: Bearer {{jwt}}
HTTP 200
