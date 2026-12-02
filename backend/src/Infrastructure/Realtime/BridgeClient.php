<?php

declare(strict_types=1);

namespace MetPoker\Infrastructure\Realtime;

use MetPoker\Application\ApplicationError;
use MetPoker\Application\Identity\Principal;

final readonly class BridgeClient
{
    public function __construct(private string $address, private BridgeCodec $codec)
    {
        if (preg_match('/^127\.0\.0\.1:[0-9]{1,5}$/D', $address) !== 1) {
            throw new \InvalidArgumentException('Realtime bridge must bind to IPv4 loopback.');
        }
    }

    public function call(
        Principal $actor,
        #[\SensitiveParameter] string $credential,
        string $type,
        ?string $roomId,
        #[\SensitiveParameter] array $payload,
        string $requestId,
    ): mixed {
        return $this->exchange([
            'type' => $type, 'room_id' => $roomId, 'payload' => (object) $payload, 'request_id' => $requestId,
            'kind' => $actor->kind, 'session_id' => $actor->sessionId, 'credential' => $credential,
        ]);
    }

    public function control(string $type): mixed
    {
        if (!in_array($type, ['authority.status', 'authority.drain'], true)) {
            throw new \InvalidArgumentException('Unknown realtime control command.');
        }
        return $this->exchange(['type' => $type]);
    }

    private function exchange(#[\SensitiveParameter] array $request): mixed
    {
        $wireId = bin2hex(random_bytes(16));
        $frame = $this->codec->seal('request', [
            'id' => $wireId, 'expires_at' => time() + 4, ...$request,
        ]) . "\n";
        $connection = @stream_socket_client('tcp://' . $this->address, timeout: 0.25);
        if ($connection === false) {
            throw new ApplicationError('SERVICE_RECOVERING', 503);
        }
        try {
            stream_set_timeout($connection, 2);
            if (fwrite($connection, $frame) !== strlen($frame)) {
                throw new \UnexpectedValueException('Incomplete request.');
            }
            $line = fgets($connection, BridgeCodec::MAX_FRAME + 1);
            if ($line === false || !str_ends_with($line, "\n")) {
                throw new \UnexpectedValueException('Incomplete reply.');
            }
            $response = $this->codec->open('response', substr($line, 0, -1));
            if (($response['id'] ?? null) !== $wireId || !is_bool($response['ok'] ?? null)) {
                throw new \UnexpectedValueException('Uncorrelated reply.');
            }
        } catch (\Throwable) {
            throw new ApplicationError('SERVICE_RECOVERING', 503);
        } finally {
            fclose($connection);
        }
        if (!$response['ok']) {
            $code = $response['code'] ?? null;
            $status = $response['status'] ?? null;
            if (!is_string($code) || preg_match('/^[A-Z][A-Z0-9_]{0,63}$/D', $code) !== 1
                || !is_int($status) || $status < 400 || $status > 599) {
                throw new ApplicationError('SERVICE_RECOVERING', 503);
            }
            throw new ApplicationError($code, $status, (array) ($response['details'] ?? []));
        }
        return $response['data'] ?? null;
    }
}
