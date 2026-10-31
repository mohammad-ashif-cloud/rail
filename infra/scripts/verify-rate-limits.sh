#!/bin/sh
# Verifies visitor-IP handling and rate limits against a RUNNING production-style stack.
# Two throwaway probe containers on the stack network act as two visitors with different IPs.
# Makes only read requests (plus failed logins for a non-existent test address); no data is changed.
#
# Usage (repository root):  sh infra/scripts/verify-rate-limits.sh [compose-project] [host] [station-code]
#   compose-project  default: railverse-prod      host  default: localhost      station  default: NDLS
# Note: it deliberately exhausts the probe IPs' limits; run it when the limits are not shared with real users.
set -eu
export MSYS_NO_PATHCONV=1   # Git Bash on Windows: keep container paths as-is

PROJECT=${1:-railverse-prod}
HOST=${2:-localhost}
STATION=${3:-NDLS}

container() { docker ps -q --filter "label=com.docker.compose.project=$PROJECT" --filter "label=com.docker.compose.service=$1" | head -1; }
WEB=$(container web)
APP=$(container app)
[ -n "$WEB" ] && [ -n "$APP" ] || { echo "stack $PROJECT is not running"; exit 2; }
NET=$(docker inspect -f '{{range $k, $v := .NetworkSettings.Networks}}{{$k}} {{end}}' "$WEB" | awk '{print $1}')
IMAGE=$(docker inspect -f '{{.Config.Image}}' "$APP")   # backend image ships curl

PASS=0; FAIL=0
check() { if [ "$2" = "$3" ]; then PASS=$((PASS + 1)); echo "PASS  $1"; else FAIL=$((FAIL + 1)); echo "FAIL  $1 (expected $3, got $2)"; fi; }

cleanup() { docker rm -f rv-probe-a rv-probe-b >/dev/null 2>&1 || true; }
trap cleanup EXIT
cleanup
for p in a b; do docker run -d --name "rv-probe-$p" --network "$NET" --entrypoint sleep "$IMAGE" 900 >/dev/null; done
ip_of() { docker inspect -f "{{(index .NetworkSettings.Networks \"$NET\").IPAddress}}" "rv-probe-$1"; }
A_IP=$(ip_of a); B_IP=$(ip_of b)
echo "visitor A = $A_IP, visitor B = $B_IP (network $NET)"

# curl inside a probe against the public HTTPS listener of the web container.
in_probe() { docker exec "rv-probe-$1" sh -c "$2"; }
CURL="curl -sk --max-time 20 -H 'Host: $HOST'"
code() { in_probe "$1" "$CURL -o /dev/null -w '%{http_code}' ${3:-} 'https://web$2'"; }
limit_of() { in_probe "$1" "$CURL -D - -o /dev/null 'https://web$2'" | tr -d '\r' | awk -F': ' 'tolower($1)=="x-ratelimit-limit"{print $2}'; }
internal_log() { docker logs --since "$1" "$WEB" 2>&1 | grep -F "$2" || true; }

# Sends requests at about 8/s (below the nginx edge rate) until Laravel answers 429; prints "<200s> <429s> <other>".
drain() {
  in_probe "$1" "ok=0; limited=0; other=0; i=0; while [ \$i -lt $3 ]; do i=\$((i+1));
    c=\$($CURL -o /dev/null -w '%{http_code}' -H \"X-Forwarded-For: 192.0.2.\$((i % 250))\" -H \"X-Real-IP: 192.0.2.\$((i % 250))\" 'https://web$2');
    case \$c in 200) ok=\$((ok+1));; 429) limited=\$((limited+1)); break;; *) other=\$((other+1));; esac; sleep 0.12; done;
    echo \$ok \$limited \$other"
}

echo "== 1. Server-rendered request: Laravel sees the real visitor, not a spoofed header"
T=$(date -u +%Y-%m-%dT%H:%M:%SZ)
code a "/stations/$STATION" "-H 'X-Forwarded-For: 192.0.2.66' -H 'X-Real-IP: 192.0.2.66'" >/dev/null
sleep 1
line=$(internal_log "$T" "GET /api/v1/stations/$STATION/live" | tail -1)
check "SSR station board fetch attributed to visitor A" "$(echo "$line" | awk '{print $1}')" "$A_IP"
# The public listener logs the raw client header as information only; what matters is what Next.js
# forwarded on the internal request (last field of the default log format).
check "Next.js forwarded A's address, not the spoofed one" "$(echo "$line" | awk -F'"' '{print $(NF-1)}')" "$A_IP"

echo "== 2. Direct API: spoofed forwarded headers do not bypass the search limit"
SEARCH_LIMIT=$(limit_of b "/api/v1/stations/search?q=zz")   # uses one of B's requests; A is untouched
set -- $(drain a "/api/v1/stations/search?q=zz" $((SEARCH_LIMIT + 5)))
check "visitor A got 200s up to the limit ($SEARCH_LIMIT)" "$1" "$SEARCH_LIMIT"
check "visitor A then got 429" "$2" "1"
check "no other status codes" "$3" "0"
check "visitor B is independent" "$(code b '/api/v1/stations/search?q=zz')" "200"

echo "== 3. Regression: visitors no longer share the server-rendering limit"
PUBLIC_LIMIT=$(limit_of a "/api/v1/trains/types")
set -- $(drain a "/api/v1/trains/types" $((PUBLIC_LIMIT + 5)))
check "visitor A exhausted the public limit ($PUBLIC_LIMIT)" "$2" "1"
T=$(date -u +%Y-%m-%dT%H:%M:%SZ)
code a "/stations/$STATION" >/dev/null
code b "/stations/$STATION" >/dev/null
sleep 1
logs=$(internal_log "$T" "GET /api/v1/stations/$STATION/live")
check "A's server-rendered fetch is limited (429)" "$(echo "$logs" | awk -v ip="$A_IP" '$1==ip{print $9}' | tail -1)" "429"
b_status=$(echo "$logs" | awk -v ip="$B_IP" '$1==ip{print $9}' | tail -1)
check "B's server-rendered fetch is not limited" "$([ "$b_status" = 200 ] || [ "$b_status" = 404 ] && echo ok || echo "$b_status")" "ok"

echo "== 4. Health checks are not throttled by visitor limits"
check "health for visitor A after exhaustion" "$(code a /api/v1/health)" "200"

echo "== 5. Login brute-force protection"
statuses=$(in_probe b "for i in 1 2 3 4 5 6 7; do $CURL -o /dev/null -w '%{http_code} ' -X POST -H 'Content-Type: application/json' -H 'Origin: https://$HOST' -d '{\"email\":\"test-probe@example.test\",\"password\":\"wrong-password-1\"}' https://web/api/session/login; done")
check "repeated failed logins end in 429" "$(echo "$statuses" | grep -c 429)" "1"

echo "== 6. nginx edge limits answer 429, never 503"
burst() { in_probe "$1" "for i in \$(seq 1 $3); do $CURL -o /dev/null -w '%{http_code}\n' 'https://web$2' & done; wait" | sort | uniq -c; }
api_burst=$(burst a /api/v1/health 120)
echo "$api_burst" | sed 's/^/      api burst: /'
check "API burst produced 429s" "$(echo "$api_burst" | awk '$2==429{print "yes"}')" "yes"
check "API burst produced no 503s" "$(echo "$api_burst" | awk '$2==503{print "yes"}')" ""
page_burst=$(burst b /robots.txt 160)
echo "$page_burst" | sed 's/^/      page burst: /'
check "page burst produced 429s" "$(echo "$page_burst" | awk '$2==429{print "yes"}')" "yes"
check "page burst produced no 503s" "$(echo "$page_burst" | awk '$2==503{print "yes"}')" ""

echo
echo "passed: $PASS  failed: $FAIL"
[ "$FAIL" -eq 0 ]
