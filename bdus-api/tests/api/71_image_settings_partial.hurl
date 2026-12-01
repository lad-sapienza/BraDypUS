# ════════════════════════════════════════════════════════════════════
# Phase 71 — Image settings are saved on their own (Config → Images)
#
# The Images panel sends only the image keys to PUT /api/config/app.
# The server must write just those: status, language and the other
# application settings stay as they were (they used to be reset to
# their defaults when absent from the payload).
# ════════════════════════════════════════════════════════════════════

# ── 71a. Read the current settings ──────────────────────────────
GET {{base_url}}/{{app_name}}/api/config/app
Authorization: Bearer {{jwt}}
HTTP 200
[Asserts]
jsonpath "$.status" == "success"
[Captures]
lang_before: jsonpath "$.main.lang"
status_before: jsonpath "$.main.status"


# ── 71a-bis. A non-default language, so a reset to defaults is visible ──
PUT {{base_url}}/{{app_name}}/api/config/app
Authorization: Bearer {{jwt}}
Content-Type: application/json
{ "lang": "it" }
HTTP 200
[Asserts]
jsonpath "$.status" == "success"


# ── 71b. Save only image settings ───────────────────────────────
PUT {{base_url}}/{{app_name}}/api/config/app
Authorization: Bearer {{jwt}}
Content-Type: application/json
{ "imageConvert": true, "imageFormat": "jpg", "imageQuality": 77, "imageDpi": 96 }
HTTP 200
[Asserts]
jsonpath "$.status" == "success"


# ── 71c. Image keys changed, everything else untouched ─────────
GET {{base_url}}/{{app_name}}/api/config/app
Authorization: Bearer {{jwt}}
HTTP 200
[Asserts]
jsonpath "$.main.imageConvert" == true
jsonpath "$.main.imageFormat"  == "jpg"
jsonpath "$.main.imageQuality" == 77
jsonpath "$.main.imageDpi"     == 96
jsonpath "$.main.lang"         == "it"
jsonpath "$.main.status"       == "{{status_before}}"


# ── 71d. Put the defaults back ──────────────────────────────────
PUT {{base_url}}/{{app_name}}/api/config/app
Authorization: Bearer {{jwt}}
Content-Type: application/json
{ "imageConvert": false, "imageFormat": "webp", "imageQuality": 85, "imageDpi": 72, "lang": "{{lang_before}}" }
HTTP 200
[Asserts]
jsonpath "$.status" == "success"
