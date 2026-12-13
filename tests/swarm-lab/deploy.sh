#!/bin/sh
# Render configs from lab.env and deploy the stack as "duo-lab".
# Swarm configs can't be changed in place: after editing lab.env or the
# templates, run `docker stack rm duo-lab`, wait a few seconds, then deploy again.
set -eu
cd "$(dirname "$0")"

[ -f lab.env ] || { echo "Copy lab.env.example to lab.env and fill it in first."; exit 1; }
[ -f certs/haproxy.pem ] || { echo "Missing certs/haproxy.pem (certificate, intermediates and private key in one file)."; exit 1; }

set -a; . ./lab.env; set +a

# Values are substituted with sed: avoid | & and \ in lab.env values
mkdir -p rendered
for f in remoteip.conf users.ldif; do
    sed -e "s|@PROXY_SUBNET@|$PROXY_SUBNET|g" \
        -e "s|@LDAP_USER@|$LDAP_USER|g" \
        -e "s|@LDAP_USER_MAIL@|$LDAP_USER_MAIL|g" \
        -e "s|@LDAP_USER_PASSWORD@|$LDAP_USER_PASSWORD|g" \
        "templates/$f" > "rendered/$f"
done

docker stack deploy -c stack.yml duo-lab
echo
echo "Deployed. Watch until every service shows 1/1:  docker service ls"
echo "Then install the app:  ./setup.sh /path/to/duo.tar.gz"
