#!/bin/sh
# Checks whether ownCloud's Apache lets a peer that is not the proxy choose
# its client address with X-Forwarded-For. Run on the lab VM.
#
#   ./check-remoteip.sh
#
# It sends a request with a forged header straight to Apache from inside the
# ownCloud container (peer 127.0.0.1), then reads the address Apache logged.
#
# Why not through HAProxy: HAProxy appends the real client address, and with
# the image default Apache stops at the first private address it meets. A LAN
# client therefore can't show the problem; an internet client (public address,
# the reporter's case) can. A peer that isn't the proxy shows the same thing.
#
# Expected with the lab's remoteip.conf: OK (127.0.0.1 logged). With the image
# default (remoteip config commented out in stack.yml, then redeployed):
# SPOOFABLE (203.0.113.5 logged).
set -eu
FORGED=203.0.113.5
TAG="remoteip-check-$$"

CID=$(docker ps -q -f name=duo-lab_owncloud | head -n 1)
[ -n "$CID" ] || { echo "ownCloud container not found. Is the stack up?"; exit 1; }

docker exec "$CID" curl -s -o /dev/null -H "X-Forwarded-For: $FORGED" "http://127.0.0.1:8080/status.php?$TAG"
sleep 2
SEEN=$(docker logs --since 5m "$CID" 2>&1 | grep "$TAG" | tail -n 1 | awk '{print $1}')

if [ -z "$SEEN" ]; then
    echo "Request not found in the ownCloud access log."
    exit 1
elif [ "$SEEN" = "$FORGED" ]; then
    echo "SPOOFABLE: Apache took the forged X-Forwarded-For ($FORGED) from a peer that isn't the proxy."
    exit 2
elif [ "$SEEN" = "127.0.0.1" ]; then
    echo "OK: Apache ignored the forged $FORGED and recorded the real peer, 127.0.0.1."
else
    echo "UNEXPECTED: Apache recorded $SEEN (sent from 127.0.0.1 with X-Forwarded-For: $FORGED)."
    exit 3
fi
