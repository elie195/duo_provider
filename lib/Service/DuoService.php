<?php

/**
 * @author El-ad Blech <elie@theinfamousblix.com>
 *
 * Duo Provider
 *
 * This code is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Affero General Public License, version 3,
 * as published by the Free Software Foundation.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU Affero General Public License for more details.
 *
 * You should have received a copy of the GNU Affero General Public License, version 3,
 * along with this program.  If not, see <http://www.gnu.org/licenses/>
 *
 */

namespace OCA\Duo\Service;

use OCP\IUser;
use OCP\ISession;
use OCP\IURLGenerator;
use OCP\IRequest;
use OCP\Template;

use Duo\DuoUniversal\Client;
use Duo\DuoUniversal\DuoException;

class DuoService implements IDuoService {

    private $appName;
    private $configService;

    /** @var ISession */
    private $session;
 
    /** @var IURLGenerator */
    private $urlGenerator;

    /** @var IRequest */
    private $request;

    /**
     * Check if a given ip is in a network
     * @param  string $ip    IP to check in IPV4 format eg. 127.0.0.1
     * @param  string $range IP/CIDR netmask eg. 127.0.0.0/24, also 127.0.0.1 is accepted and /32 assumed
     * @return boolean true if the ip is in this range / false if not.
     */
    public function ip_in_range($ip, $range) {
	if (strpos($range, '/') == false) {
            $range .= '/32';
        }
        // $range is in IP/CIDR format eg 127.0.0.1/24
        list($range, $netmask) = explode('/', $range, 2);
        $range_decimal = ip2long($range);
        $ip_decimal = ip2long($ip);
        // ip2long() returns false for IPv6 and for empty/invalid input, and
        // false & mask == 0 would match an empty range entry. Never match.
        if ($range_decimal === false || $ip_decimal === false || !ctype_digit((string)$netmask) || (int)$netmask > 32) {
            return false;
        }
        $netmask = (int)$netmask;
        $wildcard_decimal = pow(2, (32 - $netmask)) - 1;
        $netmask_decimal = ~ $wildcard_decimal;
        return (($ip_decimal & $netmask_decimal) == ($range_decimal & $netmask_decimal));
    }  

    public function __construct($appName, ConfigService $configService, ISession $session, IURLGenerator $urlGenerator, IRequest $request)
    {
        $this->appName = $appName;
        $this->configService = $configService;
        $this->session = $session;
        $this->urlGenerator = $urlGenerator;
        $this->request = $request;
    }


    /**
     * Get the IP address of the client, for IP Bypass.
     *
     * Forwarding headers (X-Forwarded-For, or whatever 'forwarded_for_headers'
     * names) are only honored when the connecting peer is listed in the
     * 'trusted_proxies' system config. The chain is then read right to left
     * and the first address that isn't a trusted proxy is the client: proxies
     * append to the header, so everything to the left of that is whatever the
     * client chose to send. (ownCloud's IRequest::getRemoteAddress() takes the
     * leftmost entry, which a client can spoof, so it isn't used here.)
     *
     * Fails closed: returns an empty array, so no bypass applies, when the
     * client can't be identified reliably. In particular, a forwarding header
     * from a peer that isn't a trusted proxy means either a spoof attempt or
     * a reverse proxy missing from 'trusted_proxies'. Using the peer's address
     * in that case would make every user appear to come from the proxy.
     *
     * @return array
     */
    public function getClient() {
        $server = $this->request->server;
        if (!is_array($server)) {
            $server = [];
        }

        $peer = isset($server['REMOTE_ADDR']) ? trim((string)$server['REMOTE_ADDR']) : '';
        if ($peer === '' || filter_var($peer, FILTER_VALIDATE_IP) === false) {
            return [];
        }

        $trustedProxies = $this->configService->getSystemValue('trusted_proxies', []);
        if (!is_array($trustedProxies)) {
            $trustedProxies = [];
        }
        $forwardedHeaders = $this->configService->getSystemValue('forwarded_for_headers', ['HTTP_X_FORWARDED_FOR']);
        if (!is_array($forwardedHeaders)) {
            $forwardedHeaders = ['HTTP_X_FORWARDED_FOR'];
        }

        $chain = [];
        foreach ($forwardedHeaders as $header) {
            if (!empty($server[$header])) {
                $chain = array_map('trim', explode(',', (string)$server[$header]));
                break;
            }
        }

        if (!in_array($peer, $trustedProxies, true)) {
            if (!empty($chain)) {
                $this->warnUntrustedForwarding($peer);
                return [];
            }
            return [$peer];
        }

        // The peer is a trusted proxy: walk the chain from the right.
        foreach (array_reverse($chain) as $ip) {
            if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
                return [];
            }
            if (!in_array($ip, $trustedProxies, true)) {
                return [$ip];
            }
        }

        // A trusted proxy sent no usable client address.
        return [];
    }

    /**
     * ownCloud asks whether 2FA applies on every request, so log this once
     * per session (and again only if the peer changes), not on every request.
     */
    private function warnUntrustedForwarding($peer) {
        if ($this->session->get('duo_ip_warning_peer') === $peer) {
            return;
        }
        try {
            $this->session->set('duo_ip_warning_peer', $peer);
        } catch (\Exception $e) {
            // Session already closed for this request: log without remembering
        }
        $this->configService->warn(
            "IP Bypass not applied: request from $peer carries a forwarding header, but $peer is not in "
            . "'trusted_proxies'. Behind a reverse proxy, either add the proxy to 'trusted_proxies' in config.php, "
            . "or have the web server set the client address (for Apache's mod_remoteip, list the proxy in "
            . "RemoteIPInternalProxy); see the Duo app's README. Logged once per session."
        );
    }

    /**
     * @param IUser $user
     */
    public function userEnabled(IUser $user)
    {
        // First, check if Duo is globally enabled in settings
        if ($this->configService->getAppValue("globalEnabled") == true) {
          // Next, check if LDAP bypass is enabled and check if the current user is an LDAP user
          if ($this->configService->getAppValue("ldapEnabled") == true) {
              $backend = $user->getBackendClassName();
                  if ($backend == 'LDAP') {
                      return false;
                  } else {
                      return true;
                  }
          }
          if ($this->configService->getAppValue("ipEnabled") == true) {
              $ipList = $this->configService->getAppValue("ipList");
              $ipListArray = array_filter(array_map('trim', explode(",", $ipList)), 'strlen');
              $networkList = $this->configService->getAppValue("networkList");
              $networkListArray = array_filter(array_map('trim', explode(",", $networkList)), 'strlen');
              foreach ($this->getClient() as $ip) {
                  if (in_array($ip,$ipListArray)) {
                      return false;
                  }
                  foreach ($networkListArray as $network) {
                      if ($this->ip_in_range($ip, $network)) {
                          return false;
                      }
                  }
              }
              return true;
          }
          // This point means that advanced options are off, but Duo is globally on
          return true;
        }
        // Globally disabled
        return false;
    }

    /**
     * Build a Duo Client instance from config
     *
     * @return Client
     * @throws DuoException
     */
    protected function buildDuoClient(): Client
    {
        $clientId     = $this->configService->getAppValue("client_id");
        $clientSecret = $this->configService->getAppValue("client_secret");
        $host         = $this->configService->getAppValue("host");

        // Duo redirects back to ownCloud's own 2FA challenge page, which is
        // reachable while 2FA is pending (app routes are not). Going through
        // the core router avoids a standalone PHP entry point, which breaks
        // with pretty URLs, symlinked app folders and nginx (issue #28).
        // Requires 'http.cookie.samesite' => 'Lax' so the session cookie is
        // sent on Duo's cross-site redirect back.
        $redirectUri = $this->urlGenerator->linkToRouteAbsolute(
            'core.TwoFactorChallenge.showChallenge',
            ['challengeProviderId' => 'duo']
        );

        return new Client($clientId, $clientSecret, $host, $redirectUri);
    }

    /**
     * Build the Duo auth URL, store state + username in session, return the challenge template.
     *
     * @param IUser $user
     * @return Template
     */
    public function renderTemplate(IUser $user)
    {
        $tmpl = new Template('duo', 'challenge');

        try {
            $duoClient = $this->buildDuoClient();
            $duoClient->healthCheck();

            // When Duo redirects back, the code and state arrive as query
            // params. Only accept the code if the state matches the nonce we
            // issued for this session, then store it so the template
            // auto-submits and validateChallenge() can exchange it.
            $incomingCode  = (string)$this->request->getParam('duo_code', '');
            $incomingState = (string)$this->request->getParam('state', '');

            // Never auto-redirect straight after something went wrong, or the
            // user would bounce back to Duo without seeing the error.
            $suppressAutoRedirect = false;
            if ($this->session->get('duo_failed')) {
                $this->session->remove('duo_failed');
                $suppressAutoRedirect = true;
            }
            $incomingError = (string)$this->request->getParam('error', '');
            if ($incomingError !== '') {
                // Log only a genuine return from Duo (state matches this
                // attempt), so a user who passed the password step can't fill
                // the log by repeating the URL. The nonce is replaced below,
                // so each Duo attempt logs at most once.
                $savedNonce = (string)$this->session->get('duo_nonce');
                if ($savedNonce !== '' && hash_equals($savedNonce, $incomingState)) {
                    $this->configService->log('Duo returned an error for ' . $user->getUID() . ': '
                        . substr($incomingError, 0, 100) . ' '
                        . substr((string)$this->request->getParam('error_description', ''), 0, 200));
                }
                $suppressAutoRedirect = true;
            }

            if ($incomingCode !== '') {
                $savedNonce = (string)$this->session->get('duo_nonce');
                $this->session->remove('duo_nonce');
                if ($savedNonce !== '' && hash_equals($savedNonce, $incomingState)) {
                    $this->session->set('duo_code', $incomingCode);
                } else {
                    $this->configService->log('Duo state mismatch for ' . $user->getUID() . ', restarting authentication');
                    $suppressAutoRedirect = true;
                }
            }

            $hasPendingCode = !empty($this->session->get('duo_code'));

            if (!$hasPendingCode) {
                $nonce = bin2hex(random_bytes(16));
                $this->session->set('duo_nonce', $nonce);
                $this->session->set('duo_username', $user->getUID());
                $duoUsername = $this->resolveDuoUsername($user);
                $authUrl = $duoClient->createAuthUrl($duoUsername, $nonce);
                $tmpl->assign('duo_auth_url', $authUrl);
            } else {
                $tmpl->assign('duo_auth_url', '');
            }

            $tmpl->assign('duo_code_pending', $hasPendingCode);
            $tmpl->assign('duo_auto_redirect', !$hasPendingCode && !$suppressAutoRedirect
                && $this->configService->getAppValue('autoRedirect') == true);
            $tmpl->assign('duo_error', null);

        } catch (DuoException $e) {
            // Details go to the log only: they can name internal hosts or
            // reveal configuration problems, and the user can't act on them
            $this->configService->log('Duo error: ' . $e->getMessage());
            $tmpl->assign('duo_auth_url', '');
            $tmpl->assign('duo_code_pending', false);
            $tmpl->assign('duo_auto_redirect', false);
            $tmpl->assign('duo_error', true);
        }

        return $tmpl;
    }

    /**
     * Validate the Duo challenge by exchanging the stored authorization code.
     *
     * @param IUser $user
     * @param string $challenge  (not used directly — code comes from session)
     * @return bool
     */
    public function validateChallenge(IUser $user, $challenge)
    {
        $code          = $this->session->get('duo_code');
        $savedUsername = $this->session->get('duo_username');

        $this->session->remove('duo_code');
        $this->session->remove('duo_username');

        if (empty($code) || $savedUsername !== $user->getUID()) {
            $this->configService->log('Duo validation failed for ' . $user->getUID());
            $this->session->set('duo_failed', true);
            return false;
        }

        try {
            $duoClient   = $this->buildDuoClient();
            $duoUsername = $this->resolveDuoUsername($user);
            $duoClient->exchangeAuthorizationCodeFor2FAResult($code, $duoUsername);
            return true;
        } catch (DuoException $e) {
            $this->configService->log('Duo exchange failed: ' . $e->getMessage());
            $this->session->set('duo_failed', true);
            return false;
        }
    }

    /**
     * Resolve the username to send to Duo, applying NetBIOS domain prepending if configured.
     *
     * @param IUser $user
     * @return string
     */
    private function resolveDuoUsername(IUser $user): string
    {
        if ($this->configService->getAppValue("netbiosEnabled") == true) {
            $netbiosDomain = $this->configService->getAppValue("netbiosDomain");
            return "$netbiosDomain\\" . $user->getUID();
        }
        return $user->getUID();
    }
}