<?php

declare(strict_types=1);

namespace MetPoker\Http;

use MetPoker\Application\ApplicationError;

final readonly class Request
{
    public const MAX_BODY_BYTES = 16_384;

    /** @param array<string, string> $headers @param array<string, string> $cookies */
    public function __construct(
        public string $method,
        public string $uri,
        public array $headers = [],
        public array $cookies = [],
        public string $body = '',
        public string $remoteAddress = '',
        public bool $https = false,
        public bool $loopbackServer = false,
    ) {
    }

    public static function fromGlobals(): self
    {
        $headers = [];
        foreach ($_SERVER as $key => $value) {
            if (!is_string($value)) {
                continue;
            }
            if (str_starts_with($key, 'HTTP_')) {
                $headers[strtolower(str_replace('_', '-', substr($key, 5)))] = $value;
            } elseif ($key === 'CONTENT_TYPE' || $key === 'CONTENT_LENGTH') {
                $headers[strtolower(str_replace('_', '-', $key))] = $value;
            }
        }
        $stream = fopen('php://input', 'rb');
        $body = $stream === false ? false : stream_get_contents($stream, self::MAX_BODY_BYTES + 1);
        if (is_resource($stream)) {
            fclose($stream);
        }
        if ($body === false) {
            throw new ApplicationError('REQUEST_BODY_UNAVAILABLE', 400);
        }
        $serverName = (string) ($_SERVER['SERVER_ADDR'] ?? $_SERVER['SERVER_NAME'] ?? '');
        return new self(
            (string) ($_SERVER['REQUEST_METHOD'] ?? ''),
            (string) ($_SERVER['REQUEST_URI'] ?? ''),
            $headers,
            array_filter($_COOKIE, is_string(...)),
            $body,
            (string) ($_SERVER['REMOTE_ADDR'] ?? ''),
            in_array(strtolower((string) ($_SERVER['HTTPS'] ?? '')), ['on', '1'], true),
            PHP_SAPI === 'cli-server' && self::isLoopback($serverName),
        );
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }

    public function cookie(string $name): ?string
    {
        $value = $this->cookies[$name] ?? null;
        return is_string($value) && strlen($value) <= 256 ? $value : null;
    }

    /** @return array{string, string} */
    public function target(): array
    {
        if (strlen($this->uri) > 4_096 || !str_starts_with($this->uri, '/')
            || str_starts_with($this->uri, '//') || preg_match('/[\x00-\x20\x7f\\\\#]/', $this->uri) === 1) {
            throw new ApplicationError('VALIDATION_ERROR');
        }
        [$path, $query] = array_pad(explode('?', $this->uri, 2), 2, '');
        return [$path, $query];
    }

    public function requestId(bool $required): string
    {
        $id = $this->header('x-request-id');
        if ($id === null && !$required) {
            return bin2hex(random_bytes(16));
        }
        if ($id === null || preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{0,127}$/D', $id) !== 1) {
            throw new ApplicationError('VALIDATION_ERROR');
        }
        return $id;
    }

    /** @return array<string, mixed> */
    public function json(): array
    {
        $declared = $this->header('content-length');
        if ($declared !== null && preg_match('/^(?:0|[1-9][0-9]{0,8})$/D', $declared) !== 1) {
            throw new ApplicationError('VALIDATION_ERROR');
        }
        if (strlen($this->body) > self::MAX_BODY_BYTES || ($declared !== null && (int) $declared > self::MAX_BODY_BYTES)) {
            throw new ApplicationError('REQUEST_TOO_LARGE', 413);
        }
        if ($declared !== null && (int) $declared !== strlen($this->body)) {
            throw new ApplicationError('VALIDATION_ERROR');
        }
        $type = $this->header('content-type');
        if (in_array($this->method, ['GET', 'DELETE'], true) && $this->body === '') {
            return [];
        }
        if ($this->method === 'GET') {
            throw new ApplicationError('VALIDATION_ERROR');
        }
        if ($type === null || preg_match('/^application\/json(?:\s*;\s*charset\s*=\s*(?:utf-8|"utf-8"))?$/iD', $type) !== 1) {
            throw new ApplicationError('UNSUPPORTED_MEDIA_TYPE', 415);
        }
        try {
            $parsed = json_decode($this->body, false, 16, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (\JsonException) {
            throw new ApplicationError('VALIDATION_ERROR');
        }
        if (!$parsed instanceof \stdClass) {
            throw new ApplicationError('VALIDATION_ERROR');
        }
        return (array) $parsed;
    }

    public static function isLoopback(string $host): bool
    {
        return in_array($host, ['127.0.0.1', '::1', '[::1]'], true);
    }
}
