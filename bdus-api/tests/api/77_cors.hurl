# ════════════════════════════════════════════════════════════════════
# Phase 77 — CORS allow-list per application (M070)
#
# What only a real request shows: the preflight and the headers sent by
# index.php. Separation between applications: PHPUnit CorsTest.
# ════════════════════════════════════════════════════════════════════


# ── 77a. Off by default ─────────────────────────────────────────────
OPTIONS {{base_url}}/{{app_name}}/api/tables
Origin: https://front.example
Access-Control-Request-Method: GET
HTTP 204
[Asserts]
header "Access-Control-Allow-Origin" not exists


# ── 77b. A value that is not an origin is refused ───────────────────
PUT {{base_url}}/{{app_name}}/api/config/app
Authorization: Bearer {{jwt}}
Content-Type: application/json
{ "cors_origins": ["*"] }
HTTP 200
[Asserts]
jsonpath "$.code" == "invalid_cors_origin"


# ── 77c. Saved from the application's settings ──────────────────────
PUT {{base_url}}/{{app_name}}/api/config/app
Authorization: Bearer {{jwt}}
Content-Type: application/json
{ "cors_origins": "https://front.example/\nhttps://other.example" }
HTTP 200
[Asserts]
jsonpath "$.status" == "success"


GET {{base_url}}/{{app_name}}/api/config/app
Authorization: Bearer {{jwt}}
HTTP 200
[Asserts]
jsonpath "$.main.cors_origins" count == 2
jsonpath "$.main.cors_origins[0]" == "https://front.example"


# ── 77d. Preflight and request from a listed origin ─────────────────
OPTIONS {{base_url}}/{{app_name}}/api/tables
Origin: https://front.example
Access-Control-Request-Method: GET
HTTP 204
[Asserts]
header "Access-Control-Allow-Origin" == "https://front.example"
header "Access-Control-Allow-Credentials" == "true"


GET {{base_url}}/{{app_name}}/api/tables
Authorization: Bearer {{jwt}}
Origin: https://front.example
HTTP 200
[Asserts]
header "Access-Control-Allow-Origin" == "https://front.example"


OPTIONS {{base_url}}/{{app_name}}/api/tables
Origin: https://unlisted.example
Access-Control-Request-Method: GET
HTTP 204
[Asserts]
header "Access-Control-Allow-Origin" not exists


# ── 77e. Before an application is chosen: the public reads only ─────
GET {{base_url}}/api/auth/apps
Origin: https://unlisted.example
HTTP 200
[Asserts]
header "Access-Control-Allow-Origin" == "https://unlisted.example"


OPTIONS {{base_url}}/api/new-app
Origin: https://unlisted.example
Access-Control-Request-Method: POST
HTTP 204
[Asserts]
header "Access-Control-Allow-Origin" not exists


# ── 77f. Emptied again ──────────────────────────────────────────────
PUT {{base_url}}/{{app_name}}/api/config/app
Authorization: Bearer {{jwt}}
Content-Type: application/json
{ "cors_origins": [] }
HTTP 200
[Asserts]
jsonpath "$.status" == "success"


GET {{base_url}}/{{app_name}}/api/tables
Authorization: Bearer {{jwt}}
Origin: https://front.example
HTTP 200
[Asserts]
header "Access-Control-Allow-Origin" not exists
