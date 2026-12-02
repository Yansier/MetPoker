<?php

declare(strict_types=1);

namespace MetPoker\Tests\Support;

/** Minimal RFC 6455 loopback client used by integration and load scripts. */
final class WireWebSocketClient
{
    private mixed $socket = null;
    private string $frames = '';
    private array $inbox = [];
    private ?int $closeCode = null;
    private ?string $room = null;

    public function __construct(int $port, string $origin, ?string $caFile = null, private readonly bool $heartbeat = true)
    {
        $context = $caFile === null ? stream_context_create() : stream_context_create(['ssl' => [
            'cafile' => $caFile, 'verify_peer' => true, 'verify_peer_name' => true, 'allow_self_signed' => false,
            'peer_name' => 'localhost',
        ]]);
        $scheme = $caFile === null ? 'tcp' : 'tls';
        $this->socket = @stream_socket_client($scheme . '://127.0.0.1:' . $port, timeout: 2.0, context: $context);
        if (!is_resource($this->socket)) {
            throw new \RuntimeException('WebSocket transport connection failed.');
        }
        try {
            stream_set_timeout($this->socket, 2);
            $key = base64_encode(random_bytes(16));
            $request = "GET /ws HTTP/1.1\r\nHost: localhost:$port\r\nConnection: Upgrade\r\nUpgrade: websocket\r\nOrigin: $origin\r\n"
                . "Sec-WebSocket-Version: 13\r\nSec-WebSocket-Key: $key\r\n\r\n";
            $this->writeAll($request);
            $status = fgets($this->socket, 4_096);
            if (!is_string($status) || !str_contains($status, ' 101 ')) {
                throw new \RuntimeException('WebSocket upgrade rejected.');
            }
            $expected = base64_encode(sha1($key . '258EAFA5-E914-47DA-95CA-C5AB0DC85B11', true));
            $verified = false;
            while (($line = fgets($this->socket, 4_096)) !== false && $line !== "\r\n") {
                if (strncasecmp($line, 'Sec-WebSocket-Accept:', 21) === 0) {
                    $verified = trim(substr($line, 21)) === $expected;
                }
            }
            if (!$verified || $line !== "\r\n") {
                throw new \RuntimeException('Invalid WebSocket upgrade response.');
            }
            stream_set_blocking($this->socket, false);
        } catch (\Throwable $error) {
            $this->close();
            throw $error;
        }
    }

    public function socket(): mixed
    {
        return $this->socket;
    }

    public function send(#[\SensitiveParameter] array $message): void
    {
        if (($message['type'] ?? null) === 'session.authenticate') {
            $this->room = $message['room_id'];
        }
        $this->frame(0x81, json_encode($message, JSON_THROW_ON_ERROR));
    }

    /** @return list<array> */
    public function poll(): array
    {
        $this->readAvailable();
        $messages = $this->inbox;
        $this->inbox = [];
        return $messages;
    }

    public function waitFor(string $type, ?string $requestId = null, float $timeout = 3.0): array
    {
        $until = microtime(true) + $timeout;
        do {
            $this->readAvailable();
            foreach ($this->inbox as $index => $message) {
                if (($message['type'] ?? null) === $type && ($requestId === null || ($message['request_id'] ?? null) === $requestId)) {
                    array_splice($this->inbox, $index, 1);
                    return $message;
                }
            }
            if (!is_resource($this->socket) || feof($this->socket) || $this->closeCode !== null) {
                break;
            }
            $read = [$this->socket];
            $write = $errors = [];
            stream_select($read, $write, $errors, 0, 20_000);
        } while (microtime(true) < $until);
        $seen = implode(',', array_column($this->inbox, 'type'));
        throw new \RuntimeException('Timed out waiting for ' . $type . '; messages=[' . $seen . '].');
    }

    private function readAvailable(): void
    {
        if (!is_resource($this->socket)) {
            return;
        }
        for ($chunk = 0; $chunk < 32; ++$chunk) {
            $bytes = fread($this->socket, 8_192);
            if (!is_string($bytes) || $bytes === '') {
                break;
            }
            $this->frames .= $bytes;
        }
        while (strlen($this->frames) >= 2) {
            $size = ord($this->frames[1]);
            if ($size & 0x80 || (ord($this->frames[0]) & 0x80) === 0) {
                throw new \UnexpectedValueException('Unsupported server frame.');
            }
            $offset = [126 => 4, 127 => 10][$size] ?? 2;
            if (strlen($this->frames) < $offset) {
                return;
            }
            $length = match ($size) {
                126 => unpack('nlength', $this->frames, 2)['length'],
                127 => unpack('Jlength', $this->frames, 2)['length'],
                default => $size,
            };
            if ($length < 0 || $length > 131_072) {
                throw new \LengthException('Server frame exceeded the test client limit.');
            }
            if (strlen($this->frames) < $offset + $length) {
                return;
            }
            $opcode = ord($this->frames[0]) & 15;
            $data = substr($this->frames, $offset, $length);
            $this->frames = substr($this->frames, $offset + $length);
            if ($opcode === 8) {
                $this->closeCode = $length >= 2 ? unpack('ncode', $data)['code'] : 1000;
            } elseif ($opcode === 9) {
                $this->frame(0x8A, $data);
            } elseif ($opcode === 1) {
                $message = json_decode($data, true, flags: JSON_THROW_ON_ERROR);
                $this->inbox[] = $message;
                if ($this->heartbeat && ($message['type'] ?? null) === 'connection.ping') {
                    $this->send(['type' => 'connection.pong', 'room_id' => $this->room,
                        'payload' => ['ping_id' => $message['payload']['ping_id']]]);
                }
            }
        }
    }

    private function frame(int $opcode, string $message): void
    {
        $mask = random_bytes(4);
        $size = strlen($message);
        $head = $size <= 125 ? chr(0x80 | $size) : "\xfe" . pack('n', $size);
        $masked = $message ^ substr(str_repeat($mask, intdiv($size + 3, 4)), 0, $size);
        $this->writeAll(chr($opcode) . $head . $mask . $masked);
    }

    private function writeAll(string $data): void
    {
        if (!is_resource($this->socket)) {
            throw new \RuntimeException('WebSocket connection is closed.');
        }
        $until = microtime(true) + 1.0;
        while ($data !== '' && microtime(true) < $until) {
            $sent = fwrite($this->socket, $data);
            if ($sent === false) {
                break;
            }
            if ($sent === 0) {
                $write = [$this->socket];
                $read = $errors = [];
                stream_select($read, $write, $errors, 0, 10_000);
            } else {
                $data = substr($data, $sent);
            }
        }
        if ($data !== '') {
            throw new \RuntimeException('Incomplete WebSocket send.');
        }
    }

    public function closeCode(): ?int
    {
        return $this->closeCode;
    }

    public function close(): void
    {
        if (is_resource($this->socket)) {
            fclose($this->socket);
        }
        $this->socket = null;
    }

    public function __destruct()
    {
        $this->close();
    }
}
