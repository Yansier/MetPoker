<?php

declare(strict_types=1);

namespace MetPoker\Tests\Integration;

use MetPoker\Http\Endpoints;
use MetPoker\Infrastructure\Persistence\SqliteStore;
use MetPoker\Infrastructure\PhaseTwo\Services;
use PHPUnit\Framework\TestCase;

final class HttpLoopbackTest extends TestCase
{
    public function testFrontControllerOverNativeLoopbackWithRealCookieAndHeaders(): void
    {
        $store = SqliteStore::temporary(sys_get_temp_dir());
        $path = $store->path;
        $keyFile = tempnam(sys_get_temp_dir(), 'metpoker-http-key-');
        $logFile = tempnam(sys_get_temp_dir(), 'metpoker-http-log-');
        $process = null;
        self::assertIsString($keyFile);
        self::assertIsString($logFile);
        try {
            $key = random_bytes(32);
            self::assertSame(64, file_put_contents($keyFile, bin2hex($key)));
            chmod($keyFile, 0600);
            $services = new Services($store, $key);
            $services->migrations->migrate();

            $listener = stream_socket_server('tcp://127.0.0.1:0');
            self::assertIsResource($listener);
            $address = stream_socket_get_name($listener, false);
            fclose($listener);
            self::assertIsString($address);
            $origin = 'http://' . $address;
            $backend = dirname(__DIR__, 2);
            $environment = [
                ...getenv(),
                'METPOKER_DB' => $path,
                'METPOKER_KEY_FILE' => $keyFile,
                'METPOKER_KEY_ID' => 'test',
                'METPOKER_ORIGIN' => $origin,
                'METPOKER_ENV' => 'testing',
                'METPOKER_TEST_LOOPBACK' => '1',
            ];
            $process = proc_open(
                [PHP_BINARY, '-S', $address, '-t', $backend . '/public', $backend . '/public/index.php'],
                [['pipe', 'r'], ['file', $logFile, 'ab'], ['file', $logFile, 'ab']],
                $pipes,
                $backend,
                $environment,
                ['bypass_shell' => true],
            );
            self::assertIsResource($process);
            fclose($pipes[0]);
            $this->waitForListener($address, $process);

            [$status, $headers, $bootstrap] = $this->send('GET', $origin . '/api/v1/auth/csrf');
            self::assertSame(200, $status, $bootstrap['error']['code'] ?? '');
            self::assertSame('no-store', $headers['cache-control'][0]);
            self::assertSame('nosniff', $headers['x-content-type-options'][0]);
            self::assertSame('no-referrer', $headers['referrer-policy'][0]);
            self::assertStringContainsString("frame-ancestors 'none'", $headers['content-security-policy'][0]);
            self::assertCount(2, $headers['set-cookie']);
            self::assertStringContainsString('HttpOnly', $headers['set-cookie'][0]);
            self::assertFalse(str_contains(implode(';', $headers['set-cookie']), 'Secure'));
            $cookies = implode('; ', array_map(static fn (string $line): string => explode(';', $line, 2)[0], $headers['set-cookie']));
            $csrf = $bootstrap['data']['csrf_token'];
            $mutationHeaders = [
                'Origin: ' . $origin,
                'Content-Type: application/json',
                'X-Request-ID: native-http-guest',
                'X-CSRF-Token: ' . $csrf,
                'Cookie: ' . $cookies,
            ];
            [$status, $headers, $guest] = $this->send('POST', $origin . '/api/v1/guest-sessions', $mutationHeaders, '{"display_name":"Guest"}');
            self::assertSame(201, $status, $guest['error']['code'] ?? '');
            self::assertSame('native-http-guest', $headers['x-request-id'][0]);
            self::assertStringStartsWith(Endpoints::GUEST . '=', $headers['set-cookie'][0]);
            self::assertFalse(isset($guest['data']['token']));
            [$status, $headers, $replay] = $this->send('POST', $origin . '/api/v1/guest-sessions', $mutationHeaders, '{"display_name":"Guest"}');
            self::assertSame(201, $status);
            self::assertSame('completed', $replay['data']['operation_status']);
            self::assertArrayNotHasKey('set-cookie', $headers);
            [$status, , $wrongOrigin] = $this->send('POST', $origin . '/api/v1/guest-sessions',
                ['Origin: http://127.0.0.1', ...array_slice($mutationHeaders, 1)], '{"display_name":"Guest"}');
            self::assertSame(403, $status);
            self::assertSame('ORIGIN_NOT_ALLOWED', $wrongOrigin['error']['code']);
            self::assertSame(1, $store->one('SELECT count(*) AS count FROM guest_sessions')['count']);
            self::assertFalse(str_contains((string) file_get_contents($logFile), $csrf));
        } finally {
            if (is_resource($process)) {
                proc_terminate($process);
                proc_close($process);
            }
            unset($store, $services);
            foreach ([$path, $path . '-wal', $path . '-shm', $path . '-journal', $keyFile, $logFile] as $file) {
                if (is_string($file) && is_file($file)) {
                    unlink($file);
                }
            }
        }
    }

    /** @param resource $process */
    private function waitForListener(string $address, $process): void
    {
        $deadline = microtime(true) + 4;
        do {
            $socket = @stream_socket_client('tcp://' . $address, timeout: 0.1);
            if (is_resource($socket)) {
                fclose($socket);
                return;
            }
            if (!proc_get_status($process)['running']) {
                self::fail('The owned loopback PHP process terminated before accepting a connection.');
            }
            usleep(20_000);
        } while (microtime(true) < $deadline);
        self::fail('The owned loopback PHP process did not open its listener.');
    }

    /** @return array{int, array<string, list<string>>, array<string, mixed>} */
    private function send(string $method, string $url, array $headers = [], string $body = ''): array
    {
        $context = stream_context_create(['http' => [
            'method' => $method,
            'header' => $headers,
            'content' => $body,
            'timeout' => 5,
            'follow_location' => 0,
            'ignore_errors' => true,
        ]]);
        $result = file_get_contents($url, context: $context);
        self::assertIsString($result);
        $lines = $http_response_header ?? [];
        self::assertSame(1, preg_match('/^HTTP\/1\.[01] ([1-5][0-9]{2})(?: |$)/D', $lines[0] ?? '', $status));
        $parsed = [];
        foreach (array_slice($lines, 1) as $line) {
            if (str_contains($line, ':')) {
                [$name, $value] = explode(':', $line, 2);
                $parsed[strtolower($name)][] = trim($value);
            }
        }
        return [(int) $status[1], $parsed, json_decode($result, true, 32, JSON_THROW_ON_ERROR)];
    }
}
