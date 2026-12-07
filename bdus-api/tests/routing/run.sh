#!/usr/bin/env bash
# Usage: run.sh <base_url> <app|api> <container holding projects/>
set -euo pipefail
BASE="$1"; MODE="$2"; CT="$3"
HERE="$(cd "$(dirname "$0")" && pwd)"

docker exec "$CT" sh -c '
  cd /var/www/html && d=projects/routing_fix
  mkdir -p $d/geodata $d/db $d/backups logs
  echo "{\"type\":\"FeatureCollection\",\"note\":\"ROUTING-GEODATA\",\"features\":[]}" > $d/geodata/layer.geojson
  echo ROUTING-SECRET > $d/db/bdus.sqlite
  echo "{\"note\":\"ROUTING-SECRET\"}" > $d/config.json
  echo ROUTING-SECRET > $d/.jwt_secret
  echo ROUTING-SECRET > $d/backups/dump.sql
  echo ROUTING-SECRET >> logs/error.log
  chown -R www-data:www-data projects logs'

rc=0
hurl --test --variable "base_url=$BASE" "$HERE/common.hurl" "$HERE/$MODE.hurl" || rc=1

# request body cap: what the interface side accepts must stop above 100 MB
if [[ "$MODE" == app ]]; then
  big=$(mktemp); dd if=/dev/zero of="$big" bs=1048576 count=101 2>/dev/null
  code=$(curl -s -o /dev/null -w '%{http_code}' -H 'Expect:' --data-binary "@$big" "$BASE/api/info" || true)
  rm -f "$big"
  [[ "$code" == 413 ]] && echo "body cap: 413 OK" || { echo "body cap: expected 413, got $code"; rc=1; }
fi

docker exec "$CT" sh -c 'rm -rf /var/www/html/projects/routing_fix'
exit $rc
