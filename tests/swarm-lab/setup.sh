#!/bin/sh
# Install the Duo app the way the official image expects (under custom/,
# a symlink to /mnt/data/apps) and connect ownCloud to the lab's LDAP.
#
#   ./setup.sh /path/to/duo.tar.gz     # the signed tarball from the "Sign app" workflow
#
# Safe to re-run: it replaces the app with the given tarball each time.
set -eu
cd "$(dirname "$0")"
TARBALL=${1:?usage: ./setup.sh /path/to/duo.tar.gz}
[ -f "$TARBALL" ] || { echo "No such file: $TARBALL"; exit 1; }
set -a; . ./lab.env; set +a

echo "Waiting for ownCloud to finish installing..."
i=0
while :; do
    C=$(docker ps -q -f name=duo-lab_owncloud -f status=running | head -n 1)
    if [ -n "$C" ] && docker exec "$C" curl -fs http://localhost:8080/status.php 2>/dev/null | grep -q '"installed":true'; then
        break
    fi
    i=$((i + 1)); [ $i -gt 120 ] && { echo "Timed out. Check: docker service logs duo-lab_owncloud"; exit 1; }
    sleep 5
done
occ() { docker exec "$C" occ "$@"; }

echo "Installing the Duo app into custom/duo (/mnt/data/apps/duo)..."
docker exec "$C" sh -c 'rm -rf /mnt/data/apps/duo && mkdir -p /mnt/data/apps'
docker cp "$TARBALL" "$C:/tmp/duo.tar.gz"
docker exec "$C" sh -c 'tar -xzf /tmp/duo.tar.gz -C /mnt/data/apps && rm /tmp/duo.tar.gz && chown -R www-data:www-data /mnt/data/apps/duo'
docker exec "$C" sh -c 'test "$(readlink -f /var/www/owncloud/custom/duo)" = /mnt/data/apps/duo' \
    || echo "WARNING: custom/duo is not the symlinked /mnt/data/apps/duo; this is not the issue #28 layout"
occ app:enable duo

echo "Connecting ownCloud to LDAP..."
occ app:enable user_ldap
CFG=$(occ config:app:get user_ldap duo_lab_config_id 2>/dev/null || true)
if [ -z "$CFG" ]; then
    OUT=$(occ ldap:create-empty-config)
    CFG=$(printf '%s\n' "$OUT" | sed -n "s/.*configID '\([^']*\)'.*/\1/p")
    [ -n "$CFG" ] || { echo "Could not read the LDAP config ID from: $OUT"; echo "Configure LDAP in the admin UI instead (see README)."; exit 1; }
    occ config:app:set user_ldap duo_lab_config_id --value="$CFG" >/dev/null
fi
set_ldap() { occ ldap:set-config "$CFG" "$1" "$2" >/dev/null; }
set_ldap ldapHost ldap
set_ldap ldapPort 389
set_ldap ldapAgentName cn=admin,dc=duolab,dc=local
set_ldap ldapAgentPassword "$LDAP_ADMIN_PASSWORD"
set_ldap ldapBase dc=duolab,dc=local
set_ldap ldapBaseUsers ou=people,dc=duolab,dc=local
set_ldap ldapUserFilterObjectclass inetOrgPerson
set_ldap ldapUserFilter '(objectclass=inetOrgPerson)'
set_ldap ldapLoginFilter '(&(objectclass=inetOrgPerson)(uid=%uid))'
set_ldap ldapUserDisplayName cn
set_ldap ldapEmailAttribute mail
# ownCloud usernames = LDAP uid, so the name sent to Duo is readable (see the main README)
set_ldap ldapExpertUsernameAttr uid
set_ldap ldapConfigurationActive 1
occ ldap:test-config "$CFG"

cat <<MSG

Done. Next:
  1. Open https://$LAB_HOSTNAME and log in as admin.
  2. In the admin settings, open the Duo MFA section and enter the Client ID,
     Client Secret and API hostname of a Duo "Web SDK" application, tick
     "Duo Enabled?" and save.
  3. Log out and log in as $LDAP_USER. Make sure that username is enrolled in Duo.
MSG
