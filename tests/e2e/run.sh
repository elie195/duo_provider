#!/bin/sh
# End-to-end tests against a real ownCloud (official owncloud/server image)
# and a fake Duo server.
#
#   sh tests/e2e/run.sh                  # http mode: no browser, ~200 MB RAM
#   sh tests/e2e/run.sh browser          # real Chromium via Playwright, ~700 MB RAM
#   sh tests/e2e/run.sh http happy_path  # selected scenarios only
#   KEEP=1 sh tests/e2e/run.sh           # leave containers running for debugging
#   APP_DIR=/path/to/checkout sh tests/e2e/run.sh   # test another copy of the app
#
# The app is installed under /var/www/owncloud/custom, which in the official
# image is a symlink to /mnt/data/apps, with pretty URLs on: the setup from
# issue #28. Files move with `docker cp` (no bind mounts) so this works on CI
# runners that talk to a remote Docker daemon.
set -eu

MODE=${1:-http}
[ $# -gt 0 ] && shift
case "$MODE" in http|browser) ;; *) echo "usage: $0 [http|browser] [scenario...]" >&2; exit 2 ;; esac

ROOT=$(cd "$(dirname "$0")/../.." && pwd)
OC_IMAGE=${OC_IMAGE:-owncloud/server:10.16.1}
PW_IMAGE=${PW_IMAGE:-mcr.microsoft.com/playwright/python:v1.49.0-noble}
ID=$$
NET="duo-e2e-net-$ID"
OC="duo-e2e-oc-$ID"
PW="duo-e2e-browser-$ID"
CLIENT_ID=DIE2ETESTCLIENT00000
SECRET=e2e-test-secret-e2e-test-secret-e2e-tes0
USER_PASSWORD=E2e-Password-123

if [ "$MODE" = http ]; then
    DEFAULT_SCENARIOS="happy_path tampered_state auto_redirect_flag duo_error_no_bounce spoofed_xff ip_bypass trusted_proxy_client_bypassed trusted_proxy_spoof_ignored"
else
    DEFAULT_SCENARIOS="happy_path tampered_state auto_redirect duo_error_no_bounce spoofed_xff ip_bypass strict_cookie_breaks_login"
fi
SCENARIOS=${*:-$DEFAULT_SCENARIOS}

log() { printf '\n== %s\n' "$*"; }
occ() { docker exec "$OC" occ "$@" >/dev/null; }

cleanup() {
    if [ "${KEEP:-}" = 1 ]; then
        echo "KEEP=1: leaving $OC${MODE:+ / $PW} on network $NET"
        return
    fi
    docker rm -f "$OC" "$PW" >/dev/null 2>&1 || true
    docker network rm "$NET" >/dev/null 2>&1 || true
}
trap cleanup EXIT

log "Starting ownCloud ($OC_IMAGE)"
docker network create "$NET" >/dev/null
docker run -d --name "$OC" --network "$NET" \
    --network-alias owncloud --network-alias duo.test --add-host duo.test:127.0.0.1 \
    -e OWNCLOUD_DOMAIN=owncloud:8080 \
    -e OWNCLOUD_TRUSTED_DOMAINS=owncloud,localhost \
    -e ADMIN_USERNAME=admin -e ADMIN_PASSWORD="$USER_PASSWORD" \
    "$OC_IMAGE" >/dev/null
i=0
until docker exec "$OC" curl -fs http://localhost:8080/status.php 2>/dev/null | grep -q '"installed":true'; do
    i=$((i + 1)); [ $i -gt 90 ] && { echo "ownCloud did not come up"; docker logs --tail 50 "$OC"; exit 1; }
    sleep 2
done

# The official image enables Apache mod_remoteip with "RemoteIPHeader
# X-Forwarded-For" and no trusted proxy list, so Apache replaces REMOTE_ADDR
# with whatever X-Forwarded-For any client sends, and removes the header
# before PHP sees it. The app cannot detect that (see README, "IP Bypass
# behind a reverse proxy"). Turn it off so the tests exercise the app's own
# client-IP logic.
# Also make PHP's opcache re-check files on every request, so config.php
# changes made with occ between scenarios apply immediately (the default
# re-checks at most every 2 seconds).
docker exec "$OC" sh -c '
    rm /etc/apache2/conf-enabled/remoteip.conf
    echo "opcache.revalidate_freq=0" > /etc/php/7.4/apache2/conf.d/99-e2e.ini
    kill -USR1 "$(pgrep -o apache2)"  # graceful reload
'
sleep 2

log "Installing the app under custom/ (symlink to /mnt/data/apps)"
docker exec "$OC" mkdir -p /mnt/data/apps/duo /tmp/e2e
COPYFILE_DISABLE=1 tar --no-xattrs -C "${APP_DIR:-$ROOT}" --exclude=./.git --exclude=./.gitea --exclude=./tests -cf - . \
    | docker cp - "$OC:/mnt/data/apps/duo"
docker cp "$ROOT/tests/e2e/." "$OC:/tmp/e2e"
docker exec "$OC" sh -c '
    set -e
    # The test copy is modified (extra CA below), so drop its signature
    rm -f /mnt/data/apps/duo/appinfo/signature.json
    openssl req -x509 -newkey rsa:2048 -nodes -days 2 -subj /CN=duo.test \
        -addext subjectAltName=DNS:duo.test \
        -keyout /tmp/e2e/duo.key -out /tmp/e2e/duo.crt 2>/dev/null
    cat /tmp/e2e/duo.crt >> /mnt/data/apps/duo/vendor/duosecurity/duo_universal_php/src/ca_certs.pem
    chown -R www-data:www-data /mnt/data/apps/duo /tmp/e2e
    test "$(readlink -f /var/www/owncloud/custom/duo)" = /mnt/data/apps/duo
'
docker exec -d "$OC" sh -c "python3 /tmp/e2e/fake_duo.py --host duo.test:8443 --client-id $CLIENT_ID \
    --secret $SECRET --cert /tmp/e2e/duo.crt --key /tmp/e2e/duo.key > /tmp/e2e/fake_duo.log 2>&1"

occ app:enable duo
occ config:app:set duo client_id --value="$CLIENT_ID"
occ config:app:set duo client_secret --value="$SECRET"
occ config:app:set duo host --value=duo.test:8443
occ config:app:set duo globalEnabled --value=1
for u in alice denied; do
    docker exec -e OC_PASS="$USER_PASSWORD" "$OC" occ user:add --password-from-env "$u" >/dev/null
done
test "$(docker exec "$OC" occ config:system:get htaccess.RewriteBase)" = / || { echo "pretty URLs are not on"; exit 1; }
SUBNET=$(docker network inspect -f '{{(index .IPAM.Config 0).Subnet}}' "$NET")

if [ "$MODE" = browser ]; then
    log "Starting headless browser ($PW_IMAGE)"
    docker run -d --name "$PW" --network "$NET" --entrypoint sleep "$PW_IMAGE" infinity >/dev/null
    # The image ships the browsers; install the matching Python package
    PW_VERSION=${PW_IMAGE##*:v}; PW_VERSION=${PW_VERSION%%-*}
    docker exec "$PW" pip install -q --disable-pip-version-check --break-system-packages "playwright==$PW_VERSION"
    docker exec "$PW" mkdir -p /e2e
    docker cp "$ROOT/tests/e2e/flow_browser.py" "$PW:/e2e/flow_browser.py"
fi

configure() {
    for key in autoRedirect ipEnabled ipList networkList; do
        docker exec "$OC" occ config:app:delete duo "$key" >/dev/null 2>&1 || true
    done
    docker exec "$OC" occ config:system:delete trusted_proxies >/dev/null 2>&1 || true
    occ config:system:set http.cookie.samesite --value=Lax
    case "$1" in
        auto_redirect|auto_redirect_flag|duo_error_no_bounce)
            occ config:app:set duo autoRedirect --value=1 ;;
        spoofed_xff)
            occ config:app:set duo ipEnabled --value=1
            occ config:app:set duo ipList --value=203.0.113.7 ;;
        ip_bypass)
            # http mode connects from 127.0.0.1, browser mode from the Docker network
            occ config:app:set duo ipEnabled --value=1
            occ config:app:set duo ipList --value=127.0.0.1
            occ config:app:set duo networkList --value="$SUBNET" ;;
        trusted_proxy_client_bypassed|trusted_proxy_spoof_ignored)
            occ config:system:set trusted_proxies 0 --value=127.0.0.1
            occ config:app:set duo ipEnabled --value=1
            occ config:app:set duo ipList --value=203.0.113.7 ;;
        strict_cookie_breaks_login)
            occ config:system:set http.cookie.samesite --value=Strict ;;
    esac
}

log "Running scenarios ($MODE mode)"
FAILED=""
for s in $SCENARIOS; do
    configure "$s"
    if [ "$MODE" = http ]; then
        docker exec "$OC" python3 /tmp/e2e/flow_http.py "$s" || FAILED="$FAILED $s"
    else
        docker exec "$PW" python3 /e2e/flow_browser.py "$s" || FAILED="$FAILED $s"
    fi
done

if [ -n "$FAILED" ]; then
    log "FAILED:$FAILED"
    echo "--- fake Duo log (last 30 lines)"
    docker exec "$OC" tail -n 30 /tmp/e2e/fake_duo.log || true
    echo "--- ownCloud log, duo entries (last 30)"
    docker exec "$OC" sh -c 'grep -h "\"app\":\"duo\"\|Duo" /mnt/data/files/owncloud.log | tail -n 30' || true
    exit 1
fi
log "All scenarios passed"
