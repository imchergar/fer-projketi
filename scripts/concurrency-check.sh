#!/usr/bin/env bash
#
# Fires N real, concurrent HTTP purchase requests at a running instance
# (docker compose up) when only one ticket is left, and proves that exactly
# one of them succeeds. This is the genuine, OS-level-parallel counterpart
# to the sequential PHPUnit test in
# tests/Feature/Ticketing/TicketPurchaseConcurrencyTest.php - see the
# "Testing the concurrency guarantee" section of README.md for why both
# exist.
#
# Usage: ./scripts/concurrency-check.sh [base_url] [concurrent_buyers]

set -euo pipefail

BASE_URL="${1:-http://localhost:8000}"
BUYERS="${2:-8}"

json() { python3 -c "import json,sys; print(json.load(sys.stdin)$1)"; }

echo "Logging in as demo@example.com ..."
TOKEN=$(curl -s -X POST "$BASE_URL/api/login" \
    -H "Content-Type: application/json" -H "Accept: application/json" \
    -d '{"email":"demo@example.com","password":"password"}' | json "['data']['token']")

echo "Creating a fresh event with capacity=1 ..."
EVENT=$(curl -s -X POST "$BASE_URL/api/events" \
    -H "Authorization: Bearer $TOKEN" -H "Content-Type: application/json" -H "Accept: application/json" \
    -d '{"name":"Concurrency check","starts_at":"2030-01-01T00:00:00Z","price":10,"capacity":1}')
EVENT_ID=$(echo "$EVENT" | json "['data']['id']")
echo "Event #$EVENT_ID created with 1 ticket available."

echo "Firing $BUYERS concurrent purchase requests ..."
mkdir -p /tmp/concurrency-check
for i in $(seq 1 "$BUYERS"); do
    curl -s -o "/tmp/concurrency-check/$i.json" -w "%{http_code}\n" \
        -X POST "$BASE_URL/api/events/$EVENT_ID/purchase" \
        -H "Authorization: Bearer $TOKEN" -H "Content-Type: application/json" -H "Accept: application/json" \
        -d '{"quantity":1,"card_name":"Concurrency Check","card_number":"4242424242424242","card_expiry":"12/30","card_cvv":"123"}' \
        > "/tmp/concurrency-check/$i.status" &
done
wait

SUCCESS=$(cat /tmp/concurrency-check/*.status | grep -c '^201' || true)
SOLDOUT=$(cat /tmp/concurrency-check/*.status | grep -c '^409' || true)

echo ""
echo "Results: $SUCCESS succeeded (201), $SOLDOUT rejected as sold out (409), out of $BUYERS requests."

SOLD=$(curl -s "$BASE_URL/api/events/$EVENT_ID" -H "Authorization: Bearer $TOKEN" -H "Accept: application/json" | json "['data']['tickets_sold']")
echo "Event now shows tickets_sold=$SOLD (capacity was 1)."

rm -rf /tmp/concurrency-check

if [ "$SUCCESS" -eq 1 ] && [ "$SOLD" -eq 1 ]; then
    echo "PASS: exactly one buyer got the last ticket."
    exit 0
else
    echo "FAIL: overselling (or underselling) occurred."
    exit 1
fi
