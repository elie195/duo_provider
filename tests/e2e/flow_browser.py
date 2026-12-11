#!/usr/bin/env python3
"""
End-to-end login scenarios in a real headless Chromium (Playwright), run in
its own container on the test network. Unlike flow_http.py this exercises
js/duo.js and the browser's SameSite cookie rules: ownCloud is served from
http://owncloud:8080 and the fake Duo from https://duo.test:8443, so Duo's
redirect back is a genuine cross-site navigation.

Usage: flow_browser.py <scenario> (see SCENARIOS at the bottom).
"""
import html, re, sys
from urllib.parse import unquote, urlsplit
from playwright.sync_api import sync_playwright, TimeoutError as PwTimeout

BASE = 'http://owncloud:8080'
PASSWORD = 'E2e-Password-123'
TIMEOUT = 20_000


class Fail(Exception):
    pass


def check(cond, msg):
    if not cond:
        raise Fail(msg)


class Session:
    def __init__(self, pw, extra_headers=None):
        self.browser = pw.chromium.launch()
        self.ctx = self.browser.new_context(ignore_https_errors=True, extra_http_headers=extra_headers or {})
        self.page = self.ctx.new_page()
        self.page.set_default_timeout(TIMEOUT)
        self.navs = []
        self.page.on('framenavigated', lambda f: self.navs.append(f.url) if f == self.page.main_frame else None)

    def close(self):
        self.browser.close()

    def login(self, user):
        self.page.goto(BASE + '/login')
        self.page.fill('#user', user)
        self.page.fill('#password', PASSWORD)
        self.page.press('#password', 'Enter')

    def wait_for(self, pattern, what):
        try:
            self.page.wait_for_url(pattern)
        except PwTimeout:
            raise Fail(f'expected {what}, stuck at {self.page.url} (navigations: {self.navs})')

    def wait_for_challenge(self):
        self.wait_for(re.compile(r'/login/challenge/duo'), 'the Duo challenge page')
        self.page.wait_for_load_state()

    def wait_for_files(self, user):
        self.wait_for(re.compile(r'/apps/files'), 'the files app')
        check(self.page.locator('head').get_attribute('data-user') == user, f'files app is not showing {user} as logged in')

    def link(self):
        link = self.page.locator('#duo-auth-link')
        check(link.count() == 1, f'no "Authenticate with Duo" link on {self.page.url}')
        return link

    def duo_visits(self):
        return [u for u in self.navs if u.startswith('https://duo.test:8443/')]

    def returned_from_duo(self):
        return [u for u in self.navs if '/login/challenge/duo?' in u and 'duo_code=' in u]


# --- scenarios ---------------------------------------------------------------

def happy_path(s):
    s.login('alice')
    s.wait_for_challenge()
    check(s.link().get_attribute('data-auto-redirect') == '0', 'auto-redirect should be off by default')
    s.link().click()
    s.wait_for_files('alice')
    back = s.returned_from_duo()
    check(back, f'never returned from Duo with a code: {s.navs}')
    check(all('index.php' not in u for u in back), f'pretty URLs expected (issue #28 setup): {back}')


def tampered_state(s):
    s.login('alice')
    s.wait_for_challenge()
    # Read where the Duo prompt would send us, without letting it navigate
    prompt = s.page.request.get(s.link().get_attribute('href')).text()
    m = re.search(r'id="return" href="([^"]+)"', prompt)
    check(m, 'Duo prompt has no return link')
    back = html.unescape(m.group(1))
    check('duo_code=' in back, f'fake Duo did not issue a code: {back}')
    s.page.goto(re.sub(r'state=[^&]+', 'state=forged-forged-forged-forged', back))
    s.page.wait_for_load_state()
    check(s.page.locator('#duo-verify-form').count() == 0, 'forged state was accepted')
    s.link()
    s.page.goto(BASE + '/apps/files/')
    s.wait_for_challenge()


def auto_redirect(s):
    # js/duo.js should go to Duo without a click, and come back logged in
    s.login('alice')
    s.wait_for_files('alice')
    check(len(s.duo_visits()) == 1, f'expected exactly one trip to Duo: {s.navs}')


def duo_error_no_bounce(s):
    # Auto-redirect is on, but after Duo returns an error the page must stay put
    s.login('denied')
    s.wait_for(re.compile(r'error=access_denied'), 'the return from Duo with an error')
    s.page.wait_for_timeout(2500)
    check('error=access_denied' in s.page.url, f'navigated away after the Duo error: {s.navs}')
    check(len(s.duo_visits()) == 1, f'bounced back to Duo: {s.duo_visits()}')
    check(s.link().get_attribute('data-auto-redirect') == '0', 'auto-redirect flag should be off after an error')


def spoofed_xff(s):
    s.login('alice')
    s.wait_for_challenge()


def ip_bypass(s):
    s.login('alice')
    s.wait_for_files('alice')
    check(not s.duo_visits(), f'went to Duo despite IP bypass: {s.navs}')


def strict_cookie_breaks_login(s):
    # Canary for the documented requirement: with SameSite=Strict the session
    # cookie is withheld on Duo's cross-site redirect back, so login fails.
    # If this starts passing, the Lax requirement may no longer apply.
    s.login('alice')
    s.wait_for_challenge()
    s.link().click()
    s.wait_for(lambda u: 'duo.test' not in u and '/login/challenge/duo' not in u, 'the return from Duo to settle')
    s.page.wait_for_load_state()
    # ownCloud saw no session on the way back, so it bounced the return URL
    # (still carrying Duo's code) to the login page
    check(urlsplit(s.page.url).path == '/login', f'expected to be sent back to the login page, got {s.page.url}')
    check('duo_code' in unquote(unquote(s.page.url)), f'login redirect does not carry the Duo return: {s.page.url}')


SCENARIOS = {f.__name__: f for f in [
    happy_path, tampered_state, auto_redirect, duo_error_no_bounce, spoofed_xff, ip_bypass, strict_cookie_breaks_login,
]}
HEADERS = {'spoofed_xff': {'X-Forwarded-For': '203.0.113.7'}}

if __name__ == '__main__':
    name = sys.argv[1]
    with sync_playwright() as pw:
        s = Session(pw, HEADERS.get(name))
        try:
            SCENARIOS[name](s)
        except Fail as e:
            print(f'FAIL {name}: {e}')
            sys.exit(1)
        finally:
            s.close()
    print(f'PASS {name}')
