# API only (BRADYPUS_SERVE_APP=0, or the bdus-api image).

# unknown paths go to PHP
GET {{base_url}}/routing_fix/data
HTTP *
[Asserts]
header "Content-Type" startsWith "application/json"

# the 404 is the web server's own page: a JSON one would mean the path went on to PHP
GET {{base_url}}/logs/error.log
HTTP 404
[Asserts]
header "Content-Type" startsWith "text/html"

GET {{base_url}}/logs/
HTTP 404

GET {{base_url}}/logs
HTTP 404

GET {{base_url}}/cache
HTTP 404

GET {{base_url}}/projects
HTTP 404

# no file of the application is served as it is: these answers come from PHP
GET {{base_url}}/composer.json
HTTP *
[Asserts]
header "Content-Type" startsWith "application/json"
body not contains "require"

GET {{base_url}}/openapi.yaml
HTTP *
[Asserts]
header "Content-Type" startsWith "application/json"

GET {{base_url}}/lib/bootstrap.php
HTTP *
[Asserts]
header "Content-Type" startsWith "application/json"

GET {{base_url}}/vendor/composer/installed.json
HTTP *
[Asserts]
header "Content-Type" startsWith "application/json"
