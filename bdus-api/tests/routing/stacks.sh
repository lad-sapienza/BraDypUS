#!/usr/bin/env bash
# Build the production images from the working tree and run the web server checks on:
# Nginx + Apache (today's reference), Apache alone, and the single image in both modes.
set -euo pipefail
HERE="$(cd "$(dirname "$0")" && pwd)"; ROOT="$(cd "$HERE/../../.." && pwd)"
NET=bdus-routing

cleanup() { docker rm -f rt-api rt-web rt-single rt-single-api >/dev/null 2>&1 || true; docker network rm $NET >/dev/null 2>&1 || true; }
trap cleanup EXIT; cleanup

docker build -q -t bdus-routing-api "$ROOT/bdus-api" >/dev/null
docker build -q -t bdus-routing-app "$ROOT/bdus-app" >/dev/null
docker build -q -t bradypus:trial -f "$ROOT/docker/single/Dockerfile" "$ROOT" >/dev/null

docker network create $NET >/dev/null
docker run -d --name rt-api --network $NET --network-alias api -p 127.0.0.1:8090:80 bdus-routing-api >/dev/null
docker run -d --name rt-web --network $NET -p 127.0.0.1:8091:80 bdus-routing-app >/dev/null
docker run -d --name rt-single --network $NET -p 127.0.0.1:8092:80 bradypus:trial >/dev/null
docker run -d --name rt-single-api --network $NET -p 127.0.0.1:8093:80 -e BRADYPUS_SERVE_APP=0 bradypus:trial >/dev/null
for p in 8090 8091 8092 8093; do
  for i in $(seq 30); do curl -sf -o /dev/null "http://localhost:$p/api/info" && break; sleep 1; done
done

result=0
run() { echo; echo "══ $1"; "$HERE/run.sh" "$2" "$3" "$4" || { echo "FAILED: $1"; result=1; }; }
run "Nginx + Apache (reference)" http://localhost:8091 app rt-api
run "Apache alone (reference)"   http://localhost:8090 api rt-api
run "Single image, interface on" http://localhost:8092 app rt-single
run "Single image, API only"     http://localhost:8093 api rt-single-api
exit $result
