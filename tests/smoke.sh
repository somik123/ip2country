#!/bin/bash
# Starts the image, waits for the real data to download, then checks the API.
# Usage: tests/smoke.sh <image>
set -u
export MSYS_NO_PATHCONV=1 # for Git Bash on Windows

IMAGE=${1:?Usage: tests/smoke.sh <image>}
TOKEN="smoke-test-token"
FAILED=0

CID=$(docker run -d -p 127.0.0.1::80 -e UPDATE_TOKEN="$TOKEN" "$IMAGE") || exit 1
trap 'docker rm -f -v "$CID" > /dev/null' EXIT
URL="http://$(docker port "$CID" 80/tcp | head -n 1)"

# check <name> <expected status> <text expected in the body> <curl arguments...>
check() {
    local name=$1 status=$2 text=$3 out
    shift 3
    out=$(curl -s -g -m 60 -w '\n%{http_code}' "$@" | tr -d '\0')
    if [ "${out##*$'\n'}" = "$status" ] && [[ "$out" == *"$text"* ]]; then
        echo "ok    $name"
    else
        echo "FAIL  $name: expected $status and '$text', got:"
        echo "$out" | head -n 20
        FAILED=1
    fi
}

echo "Waiting for the database..."
for _ in $(seq 1 100); do
    docker logs "$CID" 2>&1 | grep -q "Monitoring logs" && break
    sleep 3
done
if docker logs "$CID" 2>&1 | grep -iE "failed"; then
    echo "FAIL  setup or a data source is broken"
    FAILED=1
fi

check "IPv4 lookup"         200 '"country": "US"'    "$URL/api/v2/8.8.8.8"
check "IPv6 lookup"         200 '"country": "US"'    "$URL/api/v2/2001:4860:4860::8888"
check "base64 lookup"       200 '"country": "US"'    "$URL/api/b64/OC44LjguOA=="
check "CSV lookup IPv4"     200 '"country": "US"'    "$URL/api/v1/8.8.8.8"
check "CSV lookup IPv6"     200 '"country": "US"'    "$URL/api/v1/2001:4860:4860::8888"
check "loopback is local"   200 '"country": "Local"' "$URL/api/v2/127.0.0.1"
check "private IPv6"        200 '"country": "Local"' "$URL/api/v2/fd00::1"
check "invalid IP"          400 '"error"'            "$URL/api/v2/999.1.1.1"
check "invalid base64"      400 '"error"'            "$URL/api/b64/abc"
check "missing IP"          400 '"error"'            "$URL/api/v2"
check "array parameter"     400 '"error"'            "$URL/?mode=v2&ip[]=1"
check "unknown endpoint"    404 '"error"'            "$URL/api/bogus"
check "setup status"        200 'ready'              "$URL/api/setup"
check "update, no token"    403 'Not allowed'        "$URL/api/update"
check "update, wrong token" 403 'Not allowed'        -H "X-Update-Token: wrong" "$URL/api/update"
check "database is private" 404 ''                   "$URL/db/ip2country.sqlite"
check "CSVs are private"    404 ''                   "$URL/db/ipv4/1.csv"
check "input is escaped"    200 'value="&quot;&gt;&lt;script&gt;' "$URL/?ip=%22%3E%3Cscript%3Ealert(1)%3C/script%3E"

check "client IP via proxy" 200 '"ip": "8.8.8.8"'    -H "X-Forwarded-For: 8.8.8.8, 10.0.0.1" "$URL/api/ip"

[ "$FAILED" = 0 ] && echo "All checks passed"
exit "$FAILED"
