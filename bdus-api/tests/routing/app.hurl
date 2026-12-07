# With the interface switched on.

GET {{base_url}}/
HTTP 200
[Asserts]
header "Content-Type" startsWith "text/html"
body contains "<div id=\"app\""
header "X-Content-Type-Options" == "nosniff"
header "X-Frame-Options" == "SAMEORIGIN"
header "Referrer-Policy" == "strict-origin-when-cross-origin"

# deep links and hard refreshes
GET {{base_url}}/routing_fix/data
HTTP 200
[Asserts]
body contains "<div id=\"app\""

GET {{base_url}}/oauth-callback?app=routing_fix
HTTP 200
[Asserts]
body contains "<div id=\"app\""

# an application may be called "logs"
GET {{base_url}}/logs/data
HTTP 200
[Asserts]
body contains "<div id=\"app\""

GET {{base_url}}/favicon.svg
HTTP 200
[Asserts]
header "Content-Type" startsWith "image/svg+xml"
header "X-Content-Type-Options" == "nosniff"

# map worker: JavaScript type, and a real 404 when missing
GET {{base_url}}/assets/maplibre-gl-worker.mjs
HTTP 200
[Asserts]
header "Content-Type" startsWith "application/javascript"

GET {{base_url}}/assets/missing.mjs
HTTP 404

# /assets/ never goes to the API
GET {{base_url}}/assets/api/info
HTTP 200
[Asserts]
header "Content-Type" startsWith "text/html"

# the PHP source is not part of what is served
GET {{base_url}}/composer.json
HTTP 200
[Asserts]
body contains "<div id=\"app\""

GET {{base_url}}/lib/bootstrap.php
HTTP 200
[Asserts]
body contains "<div id=\"app\""

# headers also on what the server answers by itself (the bdus-api image alone does not add them
# to static files and to its own 404s)
GET {{base_url}}/projects/routing_fix/geodata/layer.geojson
HTTP 200
[Asserts]
header "X-Content-Type-Options" == "nosniff"
header "Referrer-Policy" == "strict-origin-when-cross-origin"

GET {{base_url}}/projects/routing_fix/db/bdus.sqlite
HTTP 404
[Asserts]
header "X-Content-Type-Options" == "nosniff"

# one copy of each header on API responses too
GET {{base_url}}/api/info
HTTP 200
[Asserts]
header "X-Content-Type-Options" == "nosniff"
header "X-Frame-Options" == "SAMEORIGIN"
header "Referrer-Policy" == "strict-origin-when-cross-origin"
