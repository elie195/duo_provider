#!/bin/sh
# Shows which client address ownCloud's Apache records for a request that
# carries a forged X-Forwarded-For header. Run on the lab VM.
#
#   ./check-remoteip.sh
#
# Expected with the lab's remoteip.conf: your real address (the forged one
# is ignored). With the image default (remoteip config commented out in
# stack.yml, then redeployed): 203.0.113.5, i.e. any client can choose its
# address.
set -eu
cd "$(dirname "$0")"
set -a; . ./lab.env; set +a
FORGED=203.0.113.5
TAG="remoteip-check-$$"

curl -sk -o /dev/null -H "X-Forwarded-For: $FORGED" "https://$LAB_HOSTNAME/status.php?$TAG"
sleep 2
SEEN=$(docker service logs --raw --since 5m duo-lab_owncloud 2>&1 | grep "$TAG" | tail -n 1 | awk '{print $1}')

if [ -z "$SEEN" ]; then
    echo "Request not found in the ownCloud access log. Is the stack up and $LAB_HOSTNAME resolving to this VM?"
    exit 1
elif [ "$SEEN" = "$FORGED" ]; then
    echo "SPOOFABLE: Apache took the forged X-Forwarded-For ($FORGED) as the client address."
    exit 2
else
    echo "OK: Apache recorded $SEEN and ignored the forged $FORGED."
fi
