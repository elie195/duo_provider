#!/usr/bin/env python3
"""
End-to-end login scenarios driven over plain HTTP (standard library only),
run inside the ownCloud container. Acts as the browser: cookie jar,
redirects, and submitting the form the way js/duo.js would.

Cannot check SameSite cookie handling or run JavaScript; flow_browser.py
covers those. Usage: flow_http.py <scenario> (see SCENARIOS at the bottom).
"""
import html, re, ssl, sys
import http.cookiejar
import urllib.request
from urllib.parse import urlencode, urlsplit

BASE = 'http://localhost:8080'
PASSWORD = 'E2e-Password-123'
CA_FILE = '/tmp/e2e/duo.crt'


class Fail(Exception):
    pass




def check(cond, msg):
    if not cond:
        raise Fail(msg)


class Browser:
    def __init__(self, extra_headers=None):
        self.jar = http.cookiejar.CookieJar()
        ctx = ssl.create_default_context(cafile=CA_FILE)
        self.visited = []  # every URL requested, redirects included
        browser = self

        class Recorder(urllib.request.HTTPRedirectHandler):
            def redirect_request(self, req, fp, code, msg, headers, newurl):
                browser.visited.append(newurl)
                return super().redirect_request(req, fp, code, msg, headers, newurl)

        self.opener = urllib.request.build_opener(
            urllib.request.HTTPCookieProcessor(self.jar),
            urllib.request.HTTPSHandler(context=ctx),
            Recorder,
        )
        self.headers = extra_headers or {}

    def request(self, url, data=None):
        if url.startswith('/'):
            url = BASE + url
        self.visited.append(url)
        body = urlencode(data).encode() if data is not None else None
        req = urllib.request.Request(url, data=body, headers=self.headers)
        with self.opener.open(req, timeout=30) as resp:
            return resp.geturl(), resp.read().decode('utf-8', 'replace')

    def duo_return_url(self, auth_url):
        """Open the (fake) Duo prompt and return the URL it sends the browser back to."""
        url, page = self.request(auth_url)
        check(url.startswith('https://duo.test:8443/'), f'expected the Duo prompt, got {url}')
        m = re.search(r'id="return" href="([^"]+)"', page)
        check(m, 'Duo prompt has no return link')
        return html.unescape(m.group(1))


def login(b, user):
    """Password step. Returns (url, html) of wherever ownCloud lands next."""
    _, page = b.request('/login')
    token = re.search(r'name="requesttoken" value="([^"]+)"', page)
    check(token, 'login form has no requesttoken')
    return b.request('/login', {'user': user, 'password': PASSWORD, 'requesttoken': html.unescape(token.group(1))})


def duo_link(page):
    m = re.search(r'<a href="([^"]+)" id="duo-auth-link"[^>]*data-auto-redirect="([01])"', page)
    check(m, 'challenge page has no "Authenticate with Duo" link')
    return html.unescape(m.group(1)), m.group(2) == '1'


def assert_on_challenge(url):
    path = urlsplit(url).path
    check(path == '/login/challenge/duo', f'expected the Duo challenge page, got {url}')


def assert_logged_in(url, page, user):
    check('/apps/files' in url, f'expected to end up in the files app, got {url}')
    check(f'data-user="{user}"' in page, f'files app is not showing {user} as logged in')


def complete_duo(b, auth_url):
    """Follow the link to (fake) Duo, land back on ownCloud, submit the form like js/duo.js."""
    url, page = b.request(b.duo_return_url(auth_url))
    assert_on_challenge(url)
    check('index.php' not in url, f'pretty URLs expected (issue #28 setup), got {url}')
    check('duo_code=' in url and 'state=' in url, f'Duo did not return a code: {url}')
    check('id="duo-verify-form"' in page, 'return page is missing the self-submitting form')
    return b.request(url, {'challenge': 'duo_redirect_complete'})


# --- scenarios ---------------------------------------------------------------

def happy_path():
    b = Browser()
    url, page = login(b, 'alice')
    assert_on_challenge(url)
    auth_url, auto = duo_link(page)
    check(not auto, 'auto-redirect should be off by default')
    check(auth_url.startswith('https://duo.test:8443/oauth/v1/authorize'), f'unexpected Duo URL {auth_url}')
    url, page = complete_duo(b, auth_url)
    assert_logged_in(url, page, 'alice')


def tampered_state():
    b = Browser()
    url, page = login(b, 'alice')
    auth_url, _ = duo_link(page)
    # Get a genuine code from Duo, but return with a forged state
    back = b.duo_return_url(auth_url)
    check('duo_code=' in back, f'fake Duo did not issue a code: {back}')
    forged = re.sub(r'state=[^&]+', 'state=forged-forged-forged-forged', back)
    url, page = b.request(forged)
    assert_on_challenge(url)
    check('id="duo-verify-form"' not in page, 'forged state was accepted')
    duo_link(page)  # back to the button
    url, page = b.request('/apps/files/')
    check('/apps/files' not in url, f'reached the files app without completing Duo: {url}')


def auto_redirect_flag():
    # JS performs the redirect; here we check the page asks for it.
    b = Browser()
    _, page = login(b, 'alice')
    _, auto = duo_link(page)
    check(auto, 'data-auto-redirect should be 1 when the setting is on')


def duo_error_no_bounce():
    b = Browser()
    _, page = login(b, 'denied')
    auth_url, auto = duo_link(page)
    check(auto, 'auto-redirect should be on for this scenario')
    url, page = b.request(b.duo_return_url(auth_url))
    assert_on_challenge(url)
    check('error=access_denied' in url, f'fake Duo should have returned an error: {url}')
    _, auto = duo_link(page)
    check(not auto, 'must not auto-redirect straight back to Duo after an error')


def spoofed_xff():
    # ipList holds 203.0.113.7; claiming it via X-Forwarded-For must not bypass Duo
    b = Browser({'X-Forwarded-For': '203.0.113.7'})
    url, _ = login(b, 'alice')
    assert_on_challenge(url)


def ip_bypass():
    # The driver's own address is on the bypass list
    b = Browser()
    url, page = login(b, 'alice')
    assert_logged_in(url, page, 'alice')


# The next two run with trusted_proxies = [127.0.0.1], i.e. the driver plays
# a reverse proxy that appends the real client address to X-Forwarded-For.

def trusted_proxy_client_bypassed():
    # Real client 203.0.113.7 is on the bypass list
    b = Browser({'X-Forwarded-For': '203.0.113.7'})
    url, page = login(b, 'alice')
    assert_logged_in(url, page, 'alice')


def trusted_proxy_spoof_ignored():
    # Client sent "203.0.113.7" itself; the proxy appended its real address
    b = Browser({'X-Forwarded-For': '203.0.113.7, 198.51.100.9'})
    url, _ = login(b, 'alice')
    assert_on_challenge(url)


SCENARIOS = {f.__name__: f for f in [
    happy_path, tampered_state, auto_redirect_flag, duo_error_no_bounce, spoofed_xff, ip_bypass,
    trusted_proxy_client_bypassed, trusted_proxy_spoof_ignored,
]}

if __name__ == '__main__':
    name = sys.argv[1]
    try:
        SCENARIOS[name]()
    except Fail as e:
        print(f'FAIL {name}: {e}')
        sys.exit(1)
    print(f'PASS {name}')
