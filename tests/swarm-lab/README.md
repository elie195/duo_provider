# Swarm test lab (issue #28 environment)

Recreates the setup from [issue #28](https://github.com/elie195/duo_provider/issues/28) on one VM:

- official `owncloud/server` image (10.16.6 by default) on Docker Swarm
- HAProxy in front, terminating TLS with your own certificate
- the app installed under `custom/` (a symlink to `/mnt/data/apps`), pretty URLs on
- LDAP users (OpenLDAP), MariaDB and Redis
- real Duo, using your own Duo account

It covers what the automated e2e tests can't: TLS termination (Duo's return URL must be `https://`), Swarm networking and the real client address (IP Bypass and the `mod_remoteip` fix), LDAP usernames, and the real Duo prompt.

## 1. The VM

Ubuntu 24.04 with 2 vCPUs, 4 GB RAM and 30–40 GB disk. The stack uses about 1 GB of RAM.

Install Docker from Docker's repository and set up a one-node swarm:

```sh
curl -fsSL https://get.docker.com | sudo sh
sudo usermod -aG docker "$USER"   # then log out and back in
docker swarm init
```

## 2. Name and certificate

1. Pick a hostname, for example `owncloud-lab.example.lan`, and add a DNS record pointing it at the VM.
2. Issue a certificate for that name from your CA. HAProxy wants the certificate, any intermediate certificates and the private key in one file:

   ```sh
   mkdir -p certs
   cat owncloud-lab.crt intermediate.crt owncloud-lab.key > certs/haproxy.pem
   ```

## 3. Configure and deploy

Copy this folder to the VM (or clone the repo there), then:

```sh
cd tests/swarm-lab
cp lab.env.example lab.env
nano lab.env          # hostname, passwords, LDAP test user
./deploy.sh
docker service ls     # wait until every service shows 1/1
```

- Set `LDAP_USER` to the username of a user enrolled in your Duo account. The plugin sends the ownCloud username to Duo, and the lab maps ownCloud usernames to the LDAP `uid`.
- `PROXY_SUBNET` must not overlap your LAN or any network your clients use. Apache trusts `X-Forwarded-For` from that whole range.
- Avoid `|`, `&` and `\` in `lab.env` values: the deploy script substitutes them into templates with `sed`.

## 4. Install the app

Get the signed `duo.tar.gz` from a "Sign app" workflow run (the artifact named `duo`), copy it to the VM, and run:

```sh
./setup.sh /path/to/duo.tar.gz
```

This installs the app into `custom/duo`, enables it, and connects ownCloud to the lab's LDAP. Re-run it with a newer tarball to upgrade the app.

Then open `https://<LAB_HOSTNAME>`, log in as `admin`, open the **Duo MFA** section of the admin settings, enter the Client ID, Client Secret and API hostname of a Duo "Web SDK" application, tick **Duo Enabled?** and save.

## 5. What to test

| Check | How | Expected |
|---|---|---|
| Login loop fixed | Log in as the LDAP user, approve in Duo | You return to `https://<host>/login/challenge/duo?duo_code=…` (no `index.php`, `https://`) and end up in Files |
| Auto-redirect | Turn on "Redirect to Duo automatically?", log in again | Goes straight to Duo, no button |
| Denied in Duo | With auto-redirect on, deny the push | You land on the button with an error, not back at Duo |
| App signature | Admin settings, or `docker exec <ownCloud container> occ integrity:check-app duo` | No integrity errors for the signed tarball |
| Forged client address ignored | `./check-remoteip.sh` on the VM | `OK: Apache ignored the forged 203.0.113.5 …` |
| IP Bypass | Advanced settings: enable IP Bypass, add your client's LAN address, log in | No Duo prompt; from another machine there is one |
| Image default is spoofable | Comment out the `configs:` entry under `owncloud` in `stack.yml`, redeploy, run `./check-remoteip.sh` | `SPOOFABLE: …`, which reproduces what the reporter's setup does today |

To find the ownCloud container for `occ` and similar commands: `docker ps -q -f name=duo-lab_owncloud`.

## Changing things

Swarm configs can't be updated in place. After editing `lab.env`, `stack.yml`, `haproxy.cfg` or the templates:

```sh
docker stack rm duo-lab
sleep 10
./deploy.sh
```

Data lives in volumes and survives this. LDAP users are only seeded when the LDAP volumes are empty; to change the test user, also remove them: `docker volume rm duo-lab_ldap_data duo-lab_ldap_config`.

## Tearing down

```sh
docker stack rm duo-lab
docker volume rm duo-lab_owncloud_data duo-lab_mariadb_data duo-lab_ldap_data duo-lab_ldap_config
```
