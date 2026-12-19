#!/usr/bin/env python3
"""
Minimal stand-in for Duo's OIDC endpoints (Universal Prompt / Web SDK v4),
used by the end-to-end tests. Standard library only.

  POST /oauth/v1/health_check  -> {"stat": "OK"}
  GET  /oauth/v1/authorize     -> a page on the Duo origin that sends the browser
                                  back to redirect_uri with duo_code + state
                                  (or error=access_denied for user "denied")
  POST /oauth/v1/token         -> id_token (HS512, signed with the client secret)

Every JWT the plugin sends is signature-checked and its audience verified,
so a misconfigured client fails here the way it would against real Duo.
"""
import argparse, base64, hashlib, hmac, html, json, secrets, ssl, sys, time
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from urllib.parse import parse_qs, urlencode, urlsplit


def b64url_decode(data):
    return base64.urlsafe_b64decode(data + '=' * (-len(data) % 4))


def b64url_encode(raw):
    return base64.urlsafe_b64encode(raw).rstrip(b'=').decode()


def jwt_encode(payload, secret):
    header = b64url_encode(json.dumps({'alg': 'HS512', 'typ': 'JWT'}).encode())
    body = b64url_encode(json.dumps(payload).encode())
    sig = hmac.new(secret.encode(), f'{header}.{body}'.encode(), hashlib.sha512).digest()
    return f'{header}.{body}.{b64url_encode(sig)}'


def jwt_decode(token, secret):
    header, body, sig = token.split('.')
    expected = hmac.new(secret.encode(), f'{header}.{body}'.encode(), hashlib.sha512).digest()
    if not hmac.compare_digest(expected, b64url_decode(sig)):
        raise ValueError('bad JWT signature')
    claims = json.loads(b64url_decode(body))
    if claims.get('exp', 0) < time.time():
        raise ValueError('JWT expired')
    return claims


class Handler(BaseHTTPRequestHandler):
    cfg = None
    codes = {}

    def log_message(self, fmt, *args):
        sys.stderr.write('fake-duo: ' + (fmt % args) + '\n')

    def _json(self, status, obj):
        body = json.dumps(obj).encode()
        self.send_response(status)
        self.send_header('Content-Type', 'application/json')
        self.send_header('Content-Length', str(len(body)))
        self.end_headers()
        self.wfile.write(body)

    def _form(self):
        length = int(self.headers.get('Content-Length', 0))
        raw = self.rfile.read(length).decode()
        # PHP's curl sends multipart/form-data for array POSTFIELDS
        ctype = self.headers.get('Content-Type', '')
        if ctype.startswith('multipart/form-data'):
            boundary = ctype.split('boundary=')[1]
            fields = {}
            for part in raw.split('--' + boundary):
                if 'name="' not in part:
                    continue
                head, _, value = part.partition('\r\n\r\n')
                name = head.split('name="')[1].split('"')[0]
                fields[name] = value.rstrip('\r\n')
            return fields
        return {k: v[0] for k, v in parse_qs(raw).items()}

    def _check_assertion(self, form, endpoint):
        claims = jwt_decode(form['client_assertion'], self.cfg.secret)
        want_aud = f'https://{self.cfg.host}{endpoint}'
        if claims.get('aud') != want_aud or claims.get('iss') != self.cfg.client_id:
            raise ValueError(f'bad assertion claims {claims}')

    def do_POST(self):
        path = urlsplit(self.path).path
        try:
            form = self._form()
            if path == '/oauth/v1/health_check':
                self._check_assertion(form, path)
                return self._json(200, {'stat': 'OK', 'response': {'timestamp': int(time.time())}})
            if path == '/oauth/v1/token':
                self._check_assertion(form, path)
                grant = self.codes.pop(form.get('code'), None)  # single use
                if grant is None:
                    return self._json(400, {'error': 'invalid_grant', 'error_description': 'unknown or reused code'})
                if form.get('redirect_uri') != grant['redirect_uri']:
                    return self._json(400, {'error': 'invalid_grant', 'error_description': 'redirect_uri mismatch'})
                now = int(time.time())
                id_token = jwt_encode({
                    'iss': f'https://{self.cfg.host}/oauth/v1/token',
                    'aud': self.cfg.client_id,
                    'iat': now,
                    'exp': now + 300,
                    'preferred_username': grant['username'],
                    'auth_result': {'result': 'allow', 'status': 'allow', 'status_msg': 'Login Successful'},
                }, self.cfg.secret)
                return self._json(200, {'id_token': id_token, 'access_token': 'fake', 'expires_in': 300, 'token_type': 'Bearer'})
            return self._json(404, {'error': 'not_found', 'error_description': path})
        except Exception as e:  # report, don't crash the server
            return self._json(400, {'error': 'invalid_request', 'error_description': str(e)})

    def do_GET(self):
        url = urlsplit(self.path)
        if url.path != '/oauth/v1/authorize':
            return self._json(404, {'error': 'not_found', 'error_description': url.path})
        query = {k: v[0] for k, v in parse_qs(url.query).items()}
        try:
            req = jwt_decode(query['request'], self.cfg.secret)
            if req.get('client_id') != self.cfg.client_id or req.get('redirect_uri') != query.get('redirect_uri'):
                raise ValueError(f'bad authorize request {req}')
        except Exception as e:
            return self._json(400, {'error': 'invalid_request', 'error_description': str(e)})

        redirect_uri, state, username = req['redirect_uri'], req['state'], req['duo_uname']
        if username == 'denied':
            params = {'error': 'access_denied', 'error_description': 'User denied', 'state': state}
        else:
            code = secrets.token_urlsafe(24)
            self.codes[code] = {'username': username, 'redirect_uri': redirect_uri}
            params = {'duo_code': code, 'state': state}
        sep = '&' if '?' in redirect_uri else '?'
        target = html.escape(redirect_uri + sep + urlencode(params))
        # Like the real prompt, the trip back starts from a page on the Duo
        # origin. A bare 302 would let the browser treat the round trip as
        # started by ownCloud and send SameSite=Strict cookies, hiding the
        # Lax requirement.
        body = (f'<!DOCTYPE html><html><head><meta http-equiv="refresh" content="0;url={target}"></head>'
                f'<body><a id="return" href="{target}">Continue</a></body></html>').encode()
        self.send_response(200)
        self.send_header('Content-Type', 'text/html; charset=utf-8')
        self.send_header('Content-Length', str(len(body)))
        self.end_headers()
        self.wfile.write(body)


def main():
    p = argparse.ArgumentParser()
    p.add_argument('--host', required=True, help='api_host as configured in the plugin, e.g. duo.test:8443')
    p.add_argument('--port', type=int, default=8443)
    p.add_argument('--client-id', required=True)
    p.add_argument('--secret', required=True)
    p.add_argument('--cert', required=True)
    p.add_argument('--key', required=True)
    cfg = p.parse_args()
    Handler.cfg = cfg
    server = ThreadingHTTPServer(('0.0.0.0', cfg.port), Handler)
    ctx = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
    ctx.load_cert_chain(cfg.cert, cfg.key)
    server.socket = ctx.wrap_socket(server.socket, server_side=True)
    sys.stderr.write(f'fake-duo: listening on {cfg.port}\n')
    server.serve_forever()


if __name__ == '__main__':
    main()
