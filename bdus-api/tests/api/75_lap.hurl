# ════════════════════════════════════════════════════════════════════
# Phase 75 — LAP plugin: activation and import of a (synthetic) database
#
# Routes exercised:
#   POST   /api/config/table/{tb}/lap
#   DELETE /api/config/table/{tb}/lap
#   POST   /api/lap/open        (after POST /api/upload)
#   GET    /api/lap/{tb}/record/{id}, /api/lap/{tb}/drawing/{id}
#   POST   /api/lap/{tb}/preview
#   POST   /api/lap/{tb}/import
#   GET    /api/lap/{tb}/pending
#   POST   /api/lap/{tb}/attach
#   GET    /api/lap/{tb}/export, /api/lap/{tb}/sheets
#   GET/POST /api/config/table/{tb}/lap/style, POST …/preview
#
# Uses its own table, lap_test. fixtures/lap_test.zip holds two drawings
# (LAP001-D1 with a photo, LAP999 with no matching record).
# ════════════════════════════════════════════════════════════════════

POST {{base_url}}/{{app_name}}/api/config/tables
Authorization: Bearer {{jwt}}
Content-Type: application/json
{ "name": "lap_test", "label": "LAP test", "is_plugin": "0" }
HTTP 200
[Asserts]
jsonpath "$.status" == "success"

POST {{base_url}}/{{app_name}}/api/config/table/lap_test/field
Authorization: Bearer {{jwt}}
Content-Type: application/json
{ "name": "inventory", "label": "Inventory", "type": "text", "db_type": "TEXT" }
HTTP 200
[Asserts]
jsonpath "$.status" == "success"

POST {{base_url}}/{{app_name}}/api/record/lap_test
Authorization: Bearer {{jwt}}
Content-Type: application/json
{ "core": { "inventory": "LAP001" } }
HTTP 200
[Captures]
lap_rec: jsonpath "$.id"
[Asserts]
jsonpath "$.status" == "success"


# ── 74a. Import refused before activation; bad settings refused ───────
POST {{base_url}}/{{app_name}}/api/lap/lap_test/preview
Authorization: Bearer {{jwt}}
Content-Type: application/json
{ "upload_id": "00000000-0000-4000-8000-000000000000", "database": "db.json" }
HTTP 200
[Asserts]
jsonpath "$.status" == "error"

POST {{base_url}}/{{app_name}}/api/config/table/lap_test/lap
Authorization: Bearer {{jwt}}
Content-Type: application/json
{ "match_field": "nope" }
HTTP 200
[Asserts]
jsonpath "$.code" == "lap_match_field_invalid"


# ── 74b. Activate ────────────────────────────────────────────────────
POST {{base_url}}/{{app_name}}/api/config/table/lap_test/lap
Authorization: Bearer {{jwt}}
Content-Type: application/json
{ "match_field": "inventory" }
HTTP 200
[Asserts]
jsonpath "$.status" == "success"
jsonpath "$.code"   == "lap_activated"
jsonpath "$.tb"     == "lap_test_lap"
jsonpath "$.settings.suffix" == "-D{n}"
jsonpath "$.resembling" == 0


# ── 74c. Upload, preview, import ─────────────────────────────────────
POST {{base_url}}/{{app_name}}/api/upload
Authorization: Bearer {{jwt}}
[MultipartFormData]
index: 0
chunk: file,fixtures/lap_test.zip; application/zip
HTTP 200
[Captures]
lap_upload: jsonpath "$.upload_id"

POST {{base_url}}/{{app_name}}/api/lap/open
Authorization: Bearer {{jwt}}
Content-Type: application/json
{ "upload_id": "{{lap_upload}}" }
HTTP 200
[Captures]
lap_temp: jsonpath "$.temp_id"
[Asserts]
jsonpath "$.status" == "success"
jsonpath "$.databases[0]" == "db.json"

POST {{base_url}}/{{app_name}}/api/lap/lap_test/preview
Authorization: Bearer {{jwt}}
Content-Type: application/json
{ "temp_id": "{{lap_temp}}", "database": "db.json" }
HTTP 200
[Asserts]
jsonpath "$.status" == "success"
jsonpath "$.counts.new" == 2
jsonpath "$.counts.matched" == 1
jsonpath "$.counts.no_record" == 1

POST {{base_url}}/{{app_name}}/api/lap/lap_test/import
Authorization: Bearer {{jwt}}
Content-Type: application/json
{ "temp_id": "{{lap_temp}}", "database": "db.json", "source": "season one" }
HTTP 200
[Asserts]
jsonpath "$.code" == "lap_imported"
jsonpath "$.counts.new" == 2

# The upload of a single database is removed once imported
POST {{base_url}}/{{app_name}}/api/lap/lap_test/import
Authorization: Bearer {{jwt}}
Content-Type: application/json
{ "temp_id": "{{lap_temp}}", "database": "db.json" }
HTTP 200
[Asserts]
jsonpath "$.code" == "upload_not_found"

# Importing the same file again changes nothing
POST {{base_url}}/{{app_name}}/api/upload
Authorization: Bearer {{jwt}}
[MultipartFormData]
index: 0
chunk: file,fixtures/lap_test.zip; application/zip
HTTP 200
[Captures]
lap_upload: jsonpath "$.upload_id"

POST {{base_url}}/{{app_name}}/api/lap/open
Authorization: Bearer {{jwt}}
Content-Type: application/json
{ "upload_id": "{{lap_upload}}" }
HTTP 200
[Captures]
lap_temp: jsonpath "$.temp_id"

POST {{base_url}}/{{app_name}}/api/lap/lap_test/import
Authorization: Bearer {{jwt}}
Content-Type: application/json
{ "temp_id": "{{lap_temp}}", "database": "db.json" }
HTTP 200
[Asserts]
jsonpath "$.counts.identical" == 2

# The drawing is on the record; its photo is not one of the record's files
GET {{base_url}}/{{app_name}}/api/record/lap_test/{{lap_rec}}
Authorization: Bearer {{jwt}}
HTTP 200
[Asserts]
body contains "LAP001-D1"
jsonpath "$.files" count == 0
jsonpath "$.schema.plugins.lap_test_lap.lap" == true

GET {{base_url}}/{{app_name}}/api/lap/lap_test/record/{{lap_rec}}
Authorization: Bearer {{jwt}}
HTTP 200
[Captures]
lap_drawing: jsonpath "$.drawings[0].id"
[Asserts]
jsonpath "$.drawings" count == 1
jsonpath "$.drawings[0].photos" == 1
jsonpath "$.drawings[0].date_created" exists
jsonpath "$.drawings[0].sw_version" exists
jsonpath "$.older" count == 0

# Redraws: switching the rule on recomputes the drawings (here none is a redraw), and off again
POST {{base_url}}/{{app_name}}/api/config/table/lap_test/lap
Authorization: Bearer {{jwt}}
Content-Type: application/json
{ "match_field": "inventory", "replace_by_id": true }
HTTP 200
[Asserts]
jsonpath "$.code" == "lap_activated"
jsonpath "$.settings.replace_by_id" == true
jsonpath "$.redraws.superseded" == 0
jsonpath "$.redraws.restored" == 0

GET {{base_url}}/{{app_name}}/api/lap/lap_test/record/{{lap_rec}}
Authorization: Bearer {{jwt}}
HTTP 200
[Asserts]
jsonpath "$.drawings" count == 1
jsonpath "$.older" count == 0

POST {{base_url}}/{{app_name}}/api/config/table/lap_test/lap
Authorization: Bearer {{jwt}}
Content-Type: application/json
{ "match_field": "inventory", "replace_by_id": false }
HTTP 200
[Asserts]
jsonpath "$.settings.replace_by_id" not exists
jsonpath "$.redraws" exists

GET {{base_url}}/{{app_name}}/api/lap/lap_test/drawing/{{lap_drawing}}?scale=2&download=1
Authorization: Bearer {{jwt}}
HTTP 200
[Asserts]
header "Content-Type" startsWith "image/svg+xml"
header "Content-Disposition" startsWith "attachment"
header "Content-Disposition" contains "_1-2.svg"
body startsWith "<svg"

GET {{base_url}}/{{app_name}}/api/lap/lap_test/drawing/999999
Authorization: Bearer {{jwt}}
HTTP 200
[Asserts]
jsonpath "$.code" == "lap_drawing_not_found"


# ── 74d. The waiting drawing gets a record on request ────────────────
GET {{base_url}}/{{app_name}}/api/lap/lap_test/pending
Authorization: Bearer {{jwt}}
HTTP 200
[Asserts]
jsonpath "$.items" count == 1
jsonpath "$.items[0].lap_id" == "LAP999"

POST {{base_url}}/{{app_name}}/api/lap/lap_test/attach
Authorization: Bearer {{jwt}}
Content-Type: application/json
{ "decisions": { "2025-01-01T11:00:00": { "create": true } } }
HTTP 200
[Asserts]
jsonpath "$.code" == "lap_attached"
jsonpath "$.attached" == 1


# ── 74e. Export back to the LAP: everything, or the records of a search
GET {{base_url}}/{{app_name}}/api/lap/lap_test/export
Authorization: Bearer {{jwt}}
HTTP 200
[Asserts]
header "Content-Type" == "application/zip"
header "Content-Disposition" startsWith "attachment"
bytes startsWith hex,504b0304;

GET {{base_url}}/{{app_name}}/api/lap/lap_test/export?qt=fast&q=LAP001
Authorization: Bearer {{jwt}}
HTTP 200
[Asserts]
header "Content-Type" == "application/zip"

GET {{base_url}}/{{app_name}}/api/lap/lap_test/export?qt=fast&q=nothing-like-this
Authorization: Bearer {{jwt}}
HTTP 200
[Asserts]
jsonpath "$.code" == "lap_nothing_to_export"


GET {{base_url}}/{{app_name}}/api/lap/lap_test/sheets?scale=3&photo=0&sort_field=id&sort_dir=desc
Authorization: Bearer {{jwt}}
HTTP 200
[Asserts]
header "Content-Type" == "application/zip"
header "Content-Disposition" contains "drawings_lap_test_1-3_"

GET {{base_url}}/{{app_name}}/api/lap/lap_test/sheets?qt=fast&q=nothing-like-this
Authorization: Bearer {{jwt}}
HTTP 200
[Asserts]
jsonpath "$.code" == "lap_nothing_to_export"

# The page: a format and an orientation from the known ones
GET {{base_url}}/{{app_name}}/api/lap/lap_test/sheets?scale=3&photo=0&format=A3&orientation=landscape
Authorization: Bearer {{jwt}}
HTTP 200
[Asserts]
header "Content-Type" == "application/zip"

GET {{base_url}}/{{app_name}}/api/lap/lap_test/sheets?scale=3&photo=0&format=A4&reduce=1
Authorization: Bearer {{jwt}}
HTTP 200
[Asserts]
header "Content-Type" == "application/zip"
header "X-Lap-Reduced" == "0"
header "X-Lap-Oversize" == "0"

GET {{base_url}}/{{app_name}}/api/lap/lap_test/sheets?format=A5
Authorization: Bearer {{jwt}}
HTTP 200
[Asserts]
jsonpath "$.code" == "invalid_parameters"

GET {{base_url}}/{{app_name}}/api/lap/lap_test/sheets?orientation=sideways
Authorization: Bearer {{jwt}}
HTTP 200
[Asserts]
jsonpath "$.code" == "invalid_parameters"

# ── 74f. The style of the drawings: try it, store it ─────────────────
GET {{base_url}}/{{app_name}}/api/config/table/lap_test/lap/style
Authorization: Bearer {{jwt}}
HTTP 200
[Asserts]
jsonpath "$.status" == "success"
jsonpath "$.defaults.axis.width" == 0.3
jsonpath "$.drawings" count == 2

POST {{base_url}}/{{app_name}}/api/config/table/lap_test/lap/style/preview
Authorization: Bearer {{jwt}}
Content-Type: application/json
{ "drawing": {{lap_drawing}}, "scale": 3, "style": { "caption": { "template": "Inv. \u007b\u007binventory\u007d\u007d" } } }
HTTP 200
[Asserts]
header "Content-Type" startsWith "image/svg+xml"
body contains "Inv. LAP001"
body contains "<metadata>"

POST {{base_url}}/{{app_name}}/api/config/table/lap_test/lap/style
Authorization: Bearer {{jwt}}
Content-Type: application/json
{ "style": { "axis": { "colour": "red" } } }
HTTP 200
[Asserts]
jsonpath "$.code" == "lap_style_invalid"

POST {{base_url}}/{{app_name}}/api/config/table/lap_test/lap/style
Authorization: Bearer {{jwt}}
Content-Type: application/json
{ "style": { "axis": { "colour": "#ff0000", "width": 0.3 } } }
HTTP 200
[Asserts]
jsonpath "$.code" == "lap_style_saved"
jsonpath "$.style.axis.colour" == "#ff0000"
jsonpath "$.style.axis.width" not exists

GET {{base_url}}/{{app_name}}/api/lap/lap_test/drawing/{{lap_drawing}}
Authorization: Bearer {{jwt}}
HTTP 200
[Asserts]
body contains "stroke=\"#ff0000\""


# ── 74g. Saving the table settings keeps the plugin; deactivate ──────
PUT {{base_url}}/{{app_name}}/api/config/table/lap_test
Authorization: Bearer {{jwt}}
Content-Type: application/json
{ "name": "lap_test", "label": "LAP test renamed", "is_plugin": "0", "order": "id", "id_field": "id", "preview": ["id"] }
HTTP 200
[Asserts]
jsonpath "$.status" == "success"

GET {{base_url}}/{{app_name}}/api/lap/lap_test/pending
Authorization: Bearer {{jwt}}
HTTP 200
[Asserts]
jsonpath "$.status" == "success"

DELETE {{base_url}}/{{app_name}}/api/config/table/lap_test/lap
Authorization: Bearer {{jwt}}
HTTP 200
[Asserts]
jsonpath "$.code" == "lap_deactivated"

POST {{base_url}}/{{app_name}}/api/lap/lap_test/preview
Authorization: Bearer {{jwt}}
Content-Type: application/json
{ "temp_id": "{{lap_temp}}", "database": "db.json" }
HTTP 200
[Asserts]
jsonpath "$.code" == "lap_not_active"
