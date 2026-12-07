# Web server rules that hold with and without the interface. Independent of the server in use:
# they pass on Nginx + Apache, on Apache alone and on the single image.
# Fixtures (app "routing_fix") are created by run.sh.

# ── the API is reached, with and without the app segment ──
GET {{base_url}}/api/info
HTTP 200
[Asserts]
header "Content-Type" startsWith "application/json"
header "X-Content-Type-Options" == "nosniff"
header "X-Frame-Options" == "SAMEORIGIN"
header "Referrer-Policy" == "strict-origin-when-cross-origin"

GET {{base_url}}/routing_fix/api/info
HTTP *
[Asserts]
header "Content-Type" startsWith "application/json"

GET {{base_url}}/logs/api/info
HTTP *
[Asserts]
header "Content-Type" startsWith "application/json"

GET {{base_url}}/index.php
HTTP *
[Asserts]
header "Content-Type" startsWith "application/json"

# the Authorization header reaches PHP: a token naming another application is refused by name
# (unsigned, for this check only: the application is read before the signature is verified)
GET {{base_url}}/routing_fix/api/files
Authorization: Bearer eyJhbGciOiJIUzI1NiIsInR5cCI6IkpXVCJ9.eyJhcHAiOiJzb21lX290aGVyX2FwcCJ9.x
HTTP 403
[Asserts]
jsonpath "$.code" == "app_mismatch"
header "X-Content-Type-Options" == "nosniff"

# ── map layers are served as files ──
GET {{base_url}}/projects/routing_fix/geodata/layer.geojson
HTTP 200
[Asserts]
body contains "ROUTING-GEODATA"

GET {{base_url}}/projects/routing_fix/geodata/missing.geojson
HTTP 404

# ── nothing else under projects/, cache/ ──
GET {{base_url}}/projects/routing_fix/db/bdus.sqlite
HTTP 404
[Asserts]
body not contains "ROUTING-SECRET"

GET {{base_url}}/projects/routing_fix/config.json
HTTP *
[Asserts]
status >= 400
body not contains "ROUTING-SECRET"

GET {{base_url}}/projects/routing_fix/.jwt_secret
HTTP *
[Asserts]
status >= 400
body not contains "ROUTING-SECRET"

GET {{base_url}}/projects/routing_fix/backups/dump.sql
HTTP 404

GET {{base_url}}/projects/
HTTP 404

GET {{base_url}}/cache/anything
HTTP 404

# the error log is never sent
GET {{base_url}}/logs/error.log
HTTP *
[Asserts]
body not contains "ROUTING-SECRET"

# ── no way out of geodata/ ──
GET {{base_url}}/projects/routing_fix/geodata/../db/bdus.sqlite
[Options]
path-as-is: true
HTTP *
[Asserts]
body not contains "ROUTING-SECRET"

GET {{base_url}}/projects/routing_fix/geodata/%2e%2e/db/bdus.sqlite
[Options]
path-as-is: true
HTTP *
[Asserts]
body not contains "ROUTING-SECRET"

GET {{base_url}}/projects/routing_fix/geodata/..%2fdb%2fbdus.sqlite
[Options]
path-as-is: true
HTTP *
[Asserts]
body not contains "ROUTING-SECRET"

GET {{base_url}}/projects/routing_fix/geodata/%2e%2e%2fconfig.json
[Options]
path-as-is: true
HTTP *
[Asserts]
body not contains "ROUTING-SECRET"

GET {{base_url}}//projects/routing_fix/db/bdus.sqlite
[Options]
path-as-is: true
HTTP *
[Asserts]
body not contains "ROUTING-SECRET"

GET {{base_url}}/assets/../projects/routing_fix/db/bdus.sqlite
[Options]
path-as-is: true
HTTP *
[Asserts]
body not contains "ROUTING-SECRET"
