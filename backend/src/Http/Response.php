<?php

declare(strict_types=1);

namespace MetPoker\Http;

final readonly class Response
{
    /** @param list<string> $cookies @param array<string, string> $headers */
    public function __construct(
        public int $status,
        public array $payload,
        public array $cookies = [],
        public array $headers = [],
    ) {
    }

    public function emit(string $requestId, bool $https): void
    {
        http_response_code($this->status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        header("Content-Security-Policy: default-src 'none'; frame-ancestors 'none'; base-uri 'none'; form-action 'none'");
        header('Referrer-Policy: no-referrer');
        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: DENY');
        header('Cross-Origin-Resource-Policy: same-origin');
        header('X-Request-ID: ' . $requestId);
        if ($https) {
            header('Strict-Transport-Security: max-age=31536000');
        }
        foreach ($this->cookies as $cookie) {
            header('Set-Cookie: ' . $cookie, false);
        }
        foreach ($this->headers as $key => $value) {
            header($key . ': ' . $value);
        }
        echo json_encode($this->payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }
}
