"""Verify existing authorization and IP limits through the local TLS acceptance site."""

import http.client
import http.cookies
import json
import socket
import ssl
import sys
import uuid


DOMAIN = 'metpoker.test'
ORIGIN = 'https://' + DOMAIN
TLS = ssl.create_default_context(cafile=sys.argv[1])


class Browser:
    def __init__(self, address):
        self.address = address
        self.cookies = http.cookies.SimpleCookie()

    def request(self, path, status, *, data=None, headers=None):
        fields = {'Host': DOMAIN, 'Connection': 'close'}
        if self.cookies:
            fields['Cookie'] = '; '.join(f'{name}={item.coded_value}' for name, item in self.cookies.items())
        body = b''
        if data is not None:
            body = json.dumps(data).encode()
            fields.update({'Origin': ORIGIN, 'X-Request-ID': uuid.uuid4().hex,
                           'Content-Type': 'application/json', 'Content-Length': str(len(body))})
        fields.update(headers or {})
        method = 'POST' if data is not None else 'GET'
        wire = [f'{method} /api/v1{path} HTTP/1.1', *(f'{key}: {value}' for key, value in fields.items())]
        with socket.create_connection(('127.0.0.1', 443), 5, source_address=(self.address, 0)) as raw:
            with TLS.wrap_socket(raw, server_hostname=DOMAIN) as stream:
                stream.sendall('\r\n'.join(wire).encode() + b'\r\n\r\n' + body)
                with http.client.HTTPResponse(stream) as response:
                    response.begin()
                    content = json.loads(response.read())
                    assert response.status == status, (path, response.status, status, content.get('error', {}).get('code'))
                    for name, value in response.getheaders():
                        if name.lower() == 'set-cookie':
                            self.cookies.load(value)
                    return content

    def bootstrap(self):
        token = self.request('/auth/csrf', 200, headers={
            'X-MetPoker-Proxy-Token': 'untrusted', 'X-MetPoker-Scheme': 'http', 'X-MetPoker-Client-IP': '192.0.2.1',
            'X-Forwarded-Proto': 'http',
        })['data']['csrf_token']
        assert (self.cookies['metpoker_preauth']['secure'] and self.cookies['metpoker_preauth']['httponly'])
        return {'X-CSRF-Token': token}


first = Browser('127.0.0.2')
proof = first.bootstrap()
dummy = {'username': 'gateway_probe', 'password': uuid.uuid4().hex}
assert first.request('/auth/login', 403, data=dummy, headers={**proof, 'Origin': 'https://unrelated.test'})['error']['code'] == 'ORIGIN_NOT_ALLOWED'
assert first.request('/auth/login', 403, data=dummy)['error']['code'] == 'CSRF_INVALID'
assert first.request('/admin/overview', 401)['error']['code'] == 'AUTH_REQUIRED'
for index in range(31):
    # A different nonexistent account isolates the existing IP quota from per-name limits.
    spoofed = f'192.0.2.{index + 1}'
    expected = 429 if index == 30 else 401
    result = first.request('/auth/login', expected, data={**dummy, 'username': f'gateway_probe_{index}'}, headers={
        **proof, 'X-Forwarded-For': spoofed, 'X-Real-IP': spoofed, 'X-MetPoker-Client-IP': spoofed,
    })
    assert result['error']['code'] == ('RATE_LIMITED' if expected == 429 else 'AUTH_INVALID_CREDENTIALS')

second = Browser('127.0.0.3')
proof = second.bootstrap()
assert second.request('/auth/login', 401, data=dummy, headers=proof)['error']['code'] == 'AUTH_INVALID_CREDENTIALS'
guest = second.request('/guest-sessions', 201, data={'display_name': 'Gateway guest'}, headers=proof)
profile = second.request('/guest-sessions/me', 200)
assert profile['data']['player_id'] == guest['data']['guest']['guest_player_id']
assert second.request('/admin/overview', 403)['error']['code'] == 'FORBIDDEN'
print('Gateway preserves TLS cookies, Origin, CSRF, role checks and client IP quota across distinct TLS peers.')
