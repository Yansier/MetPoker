<?php

declare(strict_types=1);

namespace MetPoker\Tests\Support;

use MetPoker\Http\Endpoints;

/** Native loopback HTTP with the same persistent cookie jar used by the WS exercises. */
final class WireHttpClient
{
    public readonly string $origin;
    private array $cookies = [];

    public function __construct(private readonly int $port, ?string $origin = null, private readonly ?string $caFile = null)
    {
        $this->origin = $origin ?? 'http://127.0.0.1:' . $port;
    }

    public function login(string $username, #[\SensitiveParameter] string $password): array
    {
        $this->request('GET', '/auth/csrf');
        return $this->request('POST', '/auth/login', compact('username', 'password'));
    }

    public function request(string $method, string $path, #[\SensitiveParameter] ?array $body = null, ?string $requestId = null): array
    {
        return ($this->startRequest($method, $path, $body, $requestId))();
    }

    /** Returns a response reader after the request has been sent, so tests can overlap two transports. */
    public function startRequest(string $method, string $path, #[\SensitiveParameter] ?array $body = null,
        ?string $requestId = null): \Closure
    {
        if (str_starts_with($path, '/api/v1/')) {
            $path = substr($path, strlen('/api/v1'));
        }
        $context = $this->caFile === null ? stream_context_create() : stream_context_create(['ssl' => [
            'cafile' => $this->caFile, 'verify_peer' => true, 'verify_peer_name' => true, 'peer_name' => 'localhost',
        ]]);
        $scheme = $this->caFile === null ? 'tcp' : 'tls';
        $socket = @stream_socket_client($scheme . '://127.0.0.1:' . $this->port, timeout: 1.0, context: $context);
        if (!is_resource($socket)) {
            throw new \RuntimeException('HTTP listener did not respond.');
        }
        try {
            stream_set_timeout($socket, 4);
            $headers = ['Host: 127.0.0.1:' . $this->port, 'Connection: close', 'Origin: ' . $this->origin];
            if ($this->cookies !== []) {
                $pairs = [];
                foreach ($this->cookies as $key => $value) {
                    $pairs[] = $key . '=' . $value;
                }
                $headers[] = 'Cookie: ' . implode('; ', $pairs);
            }
            if ($method !== 'GET') {
                $headers[] = 'X-Request-ID: ' . ($requestId ?? bin2hex(random_bytes(16)));
                $csrf = in_array($path, ['/auth/login', '/auth/reset-session', '/registrations', '/guest-sessions'], true)
                    ? Endpoints::PREAUTH_CSRF : Endpoints::CSRF;
                $headers[] = 'X-CSRF-Token: ' . ($this->cookies[$csrf] ?? '');
            }
            $encoded = '';
            if ($body !== null || in_array($method, ['POST', 'PATCH'], true)) {
                $encoded = json_encode((object) ($body ?? []), JSON_THROW_ON_ERROR);
                $headers[] = 'Content-Type: application/json';
                $headers[] = 'Content-Length: ' . strlen($encoded);
            }
            $request = $method . ' /api/v1' . $path . " HTTP/1.1\r\n" . implode("\r\n", $headers) . "\r\n\r\n" . $encoded;
            if (fwrite($socket, $request) !== strlen($request)) {
                throw new \RuntimeException('Incomplete HTTP request.');
            }
        } catch (\Throwable $error) {
            fclose($socket);
            throw $error;
        }
        return fn (): array => $this->read($socket);
    }

    public function cookie(string $name): ?string
    {
        return $this->cookies[$name] ?? null;
    }

    private function read($socket): array
    {
        try {
            $line = fgets($socket, 8_192);
            if (!is_string($line) || preg_match('/^HTTP\/1\.[01] ([1-5][0-9]{2}) /D', $line, $match) !== 1) {
                throw new \RuntimeException('Invalid HTTP status line.');
            }
            $status = (int) $match[1];
            $received = [];
            while (($line = fgets($socket, 8_192)) !== false && $line !== "\r\n") {
                [$key, $value] = explode(':', $line, 2);
                $key = strtolower($key);
                $value = trim($value);
                $received[$key][] = $value;
                if ($key === 'set-cookie') {
                    [$name, $cookie] = explode('=', explode(';', $value, 2)[0], 2);
                    if ($cookie === '') {
                        unset($this->cookies[$name]);
                    } else {
                        $this->cookies[$name] = $cookie;
                    }
                }
            }
            $json = stream_get_contents($socket, 262_144);
            return ['status' => $status, 'headers' => $received, ...json_decode($json, true, flags: JSON_THROW_ON_ERROR)];
        } finally {
            fclose($socket);
        }
    }
}
