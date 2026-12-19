# Duo 2FA provider for ownCloud

## About

Two-factor authentication (2FA) framework was added to ownCloud 9.1. This project leverages this new framework to integrate Duo 2FA into ownCloud.

This plugin has been updated to use Duo Security's Web SDK v4 since v2 has been deprecated. The newer framework drops the use of iframes in favor of an HTTP redirect flow (similar to OAuth/OIDC). Check out Duo's [SDK documentation](https://duo.com/docs/duoweb#upgrading-from-web-sdk-2) for more info about the SDK changes.

## Upgrading from 2.X (v2 SDK) releases to 3.X (v4 SDK)

### **IMPORTANT** Since the plugin now uses a redirect flow rather than an iframe, it is necessary to add/change the following config in `<owncloud_root>/config/config.php`:

```
'http.cookie.samesite' => 'Lax',
```

This change is necessary in order for Duo to be able to pass its authentication response back to the plugin for verification. This is because ownCloud sets `SameSite=Strict` on cookies by default, so a redirect flow like this isn't possible with this setting (the session cookie isn't sent back to ownCloud when Duo performs the redirect back to ownCloud unless it's set to `Lax`, in which case it will send these cookies when top-level redirects are performed like in this case).

`Lax` still protects against CSRF on POST requests and it only allows the cookie to be sent on top-level GET navigations. `Strict` simply does not work for OAuth/OIDC redirect flows like this. Requests that change something, including this plugin's settings, also require ownCloud's CSRF token, so they stay protected with `Lax`.

---

Existing v2 applications configured in the Duo Admin panel should still work with this new version. The **AKEY** config value is no longer used in v4. However, **IKEY** and **SKEY** have had their names changed to **Client ID** and **Client Secret**, respectively. So it's possible to use the same **IKEY** and **SKEY** values provided by Duo in this new version.

If the plugin detects existing **IKEY** and **SKEY** values, it will automatically migrate these values to the new **Client ID** and **Client Secret** fields in the settings panel. According to Duo, once a v2 application tries to authenticate for the first time using the v4 framework, the application will get migrated to v4 behind-the-scenes on Duo's side (I have not tested this however).

## IP Bypass behind a reverse proxy

**Required from v3.0.3 if you use IP Bypass and ownCloud sits behind a reverse proxy or load balancer (HAProxy, nginx, Traefik, etc.).**

The plugin only reads the client's address from `X-Forwarded-For` when the request comes from a proxy listed in `trusted_proxies` in `<owncloud_root>/config/config.php`:

```
'trusted_proxies' => ['10.0.0.5'],
// Only needed if your proxy uses a header other than X-Forwarded-For:
// 'forwarded_for_headers' => ['HTTP_X_REAL_IP'],
```

`trusted_proxies` takes exact IP addresses (no CIDR ranges), matching ownCloud's own handling of this setting.

How the plugin behaves:

- **Proxy listed in `trusted_proxies`:** the plugin reads `X-Forwarded-For` from right to left and uses the first address that isn't a trusted proxy. A client-supplied value further left is ignored, so it can't be used to fake an address on the bypass list.
- **Proxy not listed, and it sends `X-Forwarded-For`:** IP Bypass is not applied and **everyone gets the Duo prompt**. A warning naming the proxy's address is written to the ownCloud log, once per session. Add the proxy to `trusted_proxies` to restore bypass (on the official Docker image, fix `mod_remoteip` instead, as described below).
- **Proxy not listed, and it sends no forwarding header:** every request appears to come from the proxy itself. **Do not put the proxy's address, or a network containing it, in the IP Bypass list in this setup, or every user will skip Duo.** Configure the proxy to send `X-Forwarded-For` and list it in `trusted_proxies`.

The proxy must **add** the client's address to `X-Forwarded-For` (HAProxy `option forwardfor`, nginx `proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for`) or replace the header with it. A proxy that passes on the header the client sent (for example nginx with `$http_x_forwarded_for`) lets the client choose its address. The same applies to any header named in `forwarded_for_headers`: the proxy must set it, never pass the client's value through.

### Official `owncloud/server` Docker image: fix Apache's `mod_remoteip` first

The official image enables Apache's `mod_remoteip` with only `RemoteIPHeader X-Forwarded-For` (in `/etc/apache2/conf-enabled/remoteip.conf`) and no list of trusted proxies. Apache then replaces the client address with whatever `X-Forwarded-For` says, **for any client**, and removes the header before ownCloud runs. Neither this plugin nor ownCloud can tell the address was supplied by the client, so IP Bypass can be spoofed regardless of `trusted_proxies`. This also affects ownCloud itself (logs and anything else that relies on the client address).

Clients on your LAN behind the reverse proxy happen to be unaffected: Apache refuses private addresses from a proxy it wasn't told to trust, so it leaves the header alone and ownCloud sees the proxy's address. IP Bypass then doesn't apply to them, and the plugin logs the warning above. Clients connecting from the internet have public addresses, which Apache accepts, so they can supply a fake one.

If you use IP Bypass on that image, replace that file (for example with a volume mount) so Apache only accepts the header from your reverse proxy:

```
RemoteIPHeader X-Forwarded-For
RemoteIPInternalProxy 10.0.5.20
```

List only your proxy's own address (or a CIDR range that contains nothing but proxies, such as a dedicated Docker overlay subnet). **Never use a range that also contains clients**, such as your LAN: Apache reads `X-Forwarded-For` from right to left and keeps going while the address it finds is in this list, so a client inside the range would be treated as a proxy and could supply its own address. With this in place Apache hands ownCloud the real client address, and `trusted_proxies` is not needed for the plugin. If there is no reverse proxy in front of the container, remove `remoteip.conf` instead.

Before v3.0.3, the plugin trusted `X-Forwarded-For` from any client, so anyone could send a header containing an address on the bypass list and skip Duo. If you had IP Bypass enabled on an earlier version, upgrade.

## Security considerations

### Duo's New User Policy

The plugin sends the ownCloud username to Duo (with the NetBIOS domain in front, if that option is on). What happens when Duo doesn't know that username is decided by the **New User Policy** of the Duo application, not by the plugin:

- **Allow access:** the user gets in with a password only. The plugin can't tell this apart from a successful Duo login.
- **Require enrollment:** whoever logs in first enrolls a device for that user. Someone who only has the password can enroll their own phone.
- **Deny access** (recommended): unknown users can't log in. Enroll users in Duo before turning the plugin on.

Make sure ownCloud usernames match Duo usernames. With LDAP this needs the internal username attribute set (see [LDAP integration](#ldap-integration)), or ownCloud uses UUIDs that Duo never matches.

### IP Bypass and LDAP Bypass extend to app passwords

A login that skips Duo, through IP Bypass or LDAP Bypass, is a full ownCloud session. In it the user can create app passwords (Settings → Security) or connect sync clients, and ownCloud never asks for 2FA when those are used, from any address. So anyone who has a user's password and can reach a bypassed network once can get lasting access without Duo. Keep the IP Bypass list as small as possible, and check users' app passwords if a bypassed network may have been misused. LDAP Bypass means every LDAP user logs in with a password alone.

### Settings changes are logged

Every change to the Duo settings is written to the ownCloud log at warning level, with the admin who made it (the client secret only as "changed"). Watch for lines starting with `Duo settings changed by` or `Duo settings cleared by`: turning Duo off or widening IP Bypass shows up there.

## Running the tests

The unit tests live in `tests/` and run in Docker on PHP 7.4 (the version ownCloud 10 uses); no ownCloud installation is needed:

```
sh tests/run.sh                    # whole suite
sh tests/run.sh --filter GetClient # one test class
```

Test dependencies (PHPUnit) are installed into `tests/vendor`, which is gitignored. The app's own `vendor/` is left alone, and `tests/` is excluded from the signed package. The Gitea "Tests" workflow runs the suite on every push.

### End-to-end tests

`tests/e2e/run.sh` starts the official `owncloud/server` image, installs the app the way that image expects (under `custom/`, a symlink to `/mnt/data/apps`, with pretty URLs on), runs a fake Duo server, and logs in for real:

```
sh tests/e2e/run.sh            # http mode: no browser, ~200 MB RAM
sh tests/e2e/run.sh browser    # real Chromium via Playwright, ~700 MB RAM
sh tests/e2e/run.sh http happy_path tampered_state   # selected scenarios
KEEP=1 sh tests/e2e/run.sh     # leave the containers running afterwards
```

Browser mode also covers `js/duo.js` (form submission, auto-redirect) and the `SameSite` cookie requirement: one scenario checks that login fails with `Strict`. The Gitea "E2E" workflow runs both modes on pull requests into master and on pushes to master (browser mode covers the login flow; http mode adds the trusted-proxy cases). Start it from the Actions tab to run it on a branch, or to pick one mode.

### Swarm test lab

`tests/swarm-lab/` recreates the issue #28 environment on a single VM: the official image on Docker Swarm behind HAProxy doing TLS, with LDAP users and your real Duo account. See its README.

## Requirements

- PHP >=7.4
- Duo application settings (Client ID, Client Secret, API Hostname)
- ownCloud 10.0 or later (https://github.com/owncloud/core)

## Installation

### Automatically through ownCloud Marketplace (ownCloud 10.0+)

1. Download the "Duo Two-Factor Provider" app from the [ownCloud Marketplace](https://marketplace.owncloud.com/):

   ![Image of Duo in Marketplace](https://github.com/elie195/duo_provider/raw/dev/screenshots/market_duo.png)

2. Follow steps 2, 3, and 4 from the "Manually" section

### Manually

1. Clone this repo to the 'apps/duo' directory of your ownCloud installation. i.e.:

   ```
   cd /var/www/owncloud/apps && git clone https://github.com/elie195/duo_provider.git duo
   ```

2. Ensure the app is enabled in the ownCloud GUI

   ![Image of Duo app in settings](https://github.com/elie195/duo_provider/raw/master/screenshots/duo.PNG)

3. Configure your own **Client ID**, **Client Secret**, **API Host** values under **Settings** > **Admin section** > **Additional**:

   ![Image of Duo settings](https://github.com/elie195/duo_provider/raw/master/screenshots/settings.png)

4. Add/modify the `http.cookie.samesite` setting in `config.php` setting it to `Lax`.

   ![Image of ownCloud config](https://github.com/elie195/duo_provider/raw/master/screenshots/oc_config.png)

## Notes

**HTTPS _MUST_ be enabled on your ownCloud server for this plugin to work!**

**The "Clear settings" button in the settings will also disable the Duo plugin itself, so Duo is off for every user until you re-enable it! Once the plugin is disabled, its settings won't show up on the "Additional" settings page. You must re-enable the app from the "Apps" settings page to get the Duo settings to show up again.** The button asks for confirmation, and the action is logged.

### LDAP integration

If you're using LDAP, the 2FA won't work right off the bat, since ownCloud refers to LDAP users via their UUID, so I'm not able to pass the plaintext username to Duo, and the authentication fails. See issue #2 for more details.

To change the LDAP settings so that the internal identifier uses the username instead of the UUID, do the following (I'm using AD LDAP, so the attributes are named accordingly): Go into "Expert" mode in the ownCloud LDAP settings, and set "Internal Username Attribute" to "sAMAccountName". Note that this only affects new users. Existing users must be deleted and recreated, so use at your own risk.

### Added features

- December 10, 2026 (v3.0.3): Duo now redirects back to ownCloud's native 2FA challenge page instead of the standalone `duo_callback.php`, which fixes login loops with pretty URLs, symlinked app folders and nginx ([issue #28](https://github.com/elie195/duo_provider/issues/28)). **Security fixes for IP Bypass:** the client address can no longer be spoofed with an `X-Forwarded-For` header, and IPv6 clients no longer skip Duo when the network list is empty. **If ownCloud is behind a reverse proxy and you use IP Bypass, you must now add the proxy to `trusted_proxies`.** See [IP Bypass behind a reverse proxy](#ip-bypass-behind-a-reverse-proxy).
- December 10, 2026 (v3.0.3): New setting "Redirect to Duo automatically?" skips the "Authenticate with Duo" button and sends users straight to Duo after the password step. It stays off for one page load after a failed or rejected attempt, so the error is shown instead of bouncing back to Duo.
- December 18, 2026 (v3.0.3): Hardening from a security review. Changes to the Duo settings are now logged with the admin's name. "Clear settings" asks for confirmation and is a POST request. Error details from Duo are no longer shown to users (they're in the log), and Duo errors are logged at most once per login attempt. The release package no longer contains the Duo SDK's example app and tests. New [Security considerations](#security-considerations) section.
- April 22, 2026: Bugfix
- April 8, 2026: Migrated plugin from iframe-based SDK v2 to SDK v4 with Universal Prompt
- August 21, 2017: Added a "Generate" button in the Admin panel for the AKEY field. This allows an administrator to easily generate a new AKEY.
- August 12, 2017: Added ability to prepend usernames with a custom NetBIOS domain name before usernames are sent to Duo for validation. For example, if this feature is enabled and NetBIOS domain is set to "TEST", an ownCloud user with username "user" will become "TEST\user" when sending the username to Duo.([https://github.com/elie195/duo_provider/issues/11](https://github.com/elie195/duo_provider/issues/11))
- July 6, 2017: Added proxy support for the "IP Bypass" feature. When IP Bypass is enabled, the plugin will now attempt to parse the "X-Forwarded-For" header, if present. If it's not present, it will fallback to using the source IP. **Note: enabling IP Bypass can be a security risk. Only enable it if you know what you're doing!**
- June 2, 2017: Migrated the app's settings into the ownCloud UI instead of using a configuration file (duo.ini). This was done in-order to avoid tripping the built-in ownCloud file integrity check (see [issue #6](https://github.com/elie195/duo_provider/issues/6) for more details). For this reason, please delete/move your current `duo.ini` config file so that ownCloud won't identify it as an "extra" file. The `duo_php` SDK has also been updated to the latest version available on [Github](https://github.com/duosecurity/duo_php).
- August 27, 2016: You may now configure specific client IP addresses to bypass Duo 2FA in duo.ini. Check duo.ini.example for more details. ([https://github.com/elie195/duo_provider/issues/3](https://github.com/elie195/duo_provider/issues/3))
- August 27, 2016: You may now configure an option in duo.ini to bypass Duo 2FA for LDAP users only. Check duo.ini.example for more details.([https://github.com/elie195/duo_provider/issues/4](https://github.com/elie195/duo_provider/issues/4))

This has been tested on ownCloud 10.16.0 Stable on Ubuntu 22.04 with PHP 7.4 installed according to ownCloud's docs: https://doc.owncloud.com/server/next/admin_manual/installation/quick_guides/ubuntu_22_04.html

See https://duo.com/docs/duoweb for more info on the Duo Web SDK.

Check out my ownCloud Application page: https://apps.owncloud.com/content/show.php?content=174748

**New (June 2, 2017)**: Now in the ownCloud Marketplace: https://marketplace.owncloud.com/apps/duo
