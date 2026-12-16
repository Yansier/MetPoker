<?php

declare(strict_types=1);

namespace MetPoker\Infrastructure\Realtime;

use MetPoker\Application\ApplicationError;
use MetPoker\Application\Persistence\Clock;
use MetPoker\Application\Persistence\Ids;
use MetPoker\Application\Realtime\RealtimeIdentity;
use MetPoker\Application\Realtime\RoomAuthority;
use MetPoker\Application\Realtime\Tickets;
use MetPoker\Http\Input;
use MetPoker\Http\RoomRoute;
use Workerman\Connection\TcpConnection;
use Workerman\Protocols\Http\Request;

final class WebSocketServer
{
    private const AUTHENTICATE_MS = 5_000;
    private const HEARTBEAT_INTERVAL_MS = 20_000;
    private const HEARTBEAT_RESPONSE_MS = 10_000;
    private const MAX_CLIENTS = 128;
    private const MAX_MESSAGES_PER_SECOND = 40;
    private const MAX_FRAME = 16_384;
    private const MAX_SEND_BUFFER = 131_072;
    /** @var array<int, WebSocketPeer> */
    private array $peers = [];
    private int $peakPeers = 0;
    private int $peakSendBuffer = 0;
    private int $peakFrameBytes = 0;
    private int $heartbeatTimeouts = 0;

    public function __construct(
        private readonly RealtimeConfig $config,
        private readonly RoomAuthority $authority,
        private readonly RealtimeIdentity $identity,
        private readonly Tickets $tickets,
        private readonly Clock $clock,
        private readonly Ids $ids,
        private readonly bool $observeMetrics = false,
        private readonly ?\Closure $testFailure = null,
    ) {
    }

    public function listen(): void
    {
        $worker = $this->config->webSocketWorker();
        $worker->name = 'metpoker-websocket';
        $worker->onConnect = $this->accept(...);
        $worker->onWebSocketConnect = $this->upgrade(...);
        $worker->onMessage = $this->receive(...);
        $worker->onClose = $this->disconnected(...);
        $worker->onBufferFull = function (TcpConnection $socket): void {
            $socket->destroy();
        };
        $this->authority->onChange($this->publish(...));
        $worker->listen();
    }

    /** Evaluate deadlines separately from database write attempts. */
    public function poll(): void
    {
        $now = self::milliseconds();
        foreach ($this->peers as $peer) {
            if ($peer->actor === null) {
                if ($now >= $peer->authenticateBy) {
                    $this->close($peer, 4001);
                }
                continue;
            }
            if (!$this->authority->isConnected($peer->id())) {
                $this->close($peer, 4003);
                continue;
            }
            if ($now < $peer->pingAt) {
                continue;
            }
            if ($peer->ping !== null) {
                ++$this->heartbeatTimeouts;
                $this->close($peer, 4001);
                continue;
            }
            $peer->ping = $this->ids->newId('ping');
            $peer->pingAt = $now + self::HEARTBEAT_RESPONSE_MS;
            $this->send($peer, 'connection.ping', ['ping_id' => $peer->ping]);
        }
    }

    /** @return array{peers:int,peak_peers:int,peak_send_buffer_bytes:int,peak_frame_bytes:int,heartbeat_timeouts:int} */
    public function metrics(): array
    {
        return ['peers' => count($this->peers), 'peak_peers' => $this->peakPeers,
            'peak_send_buffer_bytes' => $this->peakSendBuffer, 'peak_frame_bytes' => $this->peakFrameBytes,
            'heartbeat_timeouts' => $this->heartbeatTimeouts];
    }

    private function accept(TcpConnection $socket): void
    {
        if (count($this->peers) >= self::MAX_CLIENTS) {
            $socket->close();
            return;
        }
        $socket->maxPackageSize = self::MAX_FRAME + 14;
        $socket->maxSendBufferSize = self::MAX_SEND_BUFFER;
        $this->peers[$socket->id] = new WebSocketPeer($socket, self::milliseconds() + self::AUTHENTICATE_MS);
        $this->peakPeers = max($this->peakPeers, count($this->peers));
    }

    private function upgrade(TcpConnection $socket, Request $request): void
    {
        $peer = $this->peers[$socket->id] ?? null;
        if ($peer === null || $request->method() !== 'GET' || $request->uri() !== '/ws'
            || $request->header('origin') !== $this->config->origin) {
            $socket->close("HTTP/1.1 403 Forbidden\r\nConnection: close\r\nContent-Length: 0\r\n\r\n", true);
            return;
        }
        $socket->websocketType = "\x81";
        $peer->upgraded = true;
    }

    private function receive(TcpConnection $socket, #[\SensitiveParameter] string $data): void
    {
        $peer = $this->peers[$socket->id] ?? null;
        if ($peer === null || !$peer->upgraded) {
            $socket->close();
            return;
        }
        $requestId = null;
        try {
            $this->limit($peer);
            $message = self::decode($data);
            $type = $message['type'];
            $requestId = $message['request_id'] ?? null;
            if ($peer->actor === null) {
                if ($type !== 'session.authenticate' || self::milliseconds() >= $peer->authenticateBy) {
                    $this->close($peer, 4001);
                    return;
                }
                $this->authenticate($peer, $message);
                return;
            }
            if ($type === 'session.authenticate') {
                throw new ApplicationError('SESSION_ALREADY_AUTHENTICATED', 409);
            }
            $this->command($peer, $message);
        } catch (ApplicationError $error) {
            $this->reject($peer, $error, $requestId);
        } catch (\Throwable $error) {
            $this->testFailure?->__invoke($error);
            $this->reject($peer, new ApplicationError('INTERNAL_ERROR', 500), $requestId);
        }
    }

    private function authenticate(WebSocketPeer $peer, #[\SensitiveParameter] array $message): void
    {
        $roomId = Input::text($message['room_id'] ?? null, 128);
        $payload = RoomRoute::normalize($message['payload'], ['ticket' => 'id'], []);
        $actor = $this->tickets->exchange($payload['ticket'], $roomId);
        $snapshot = $this->authority->connect($peer->id(), $actor, $roomId);
        $peer->actor = $actor;
        $peer->roomId = $roomId;
        $peer->pingAt = self::milliseconds() + self::HEARTBEAT_INTERVAL_MS;
        $this->sendProjection($peer, ['type' => 'room.snapshot', 'payload' => $snapshot], $message['request_id'] ?? null);
    }

    private function command(WebSocketPeer $peer, array $message): void
    {
        $actor = $this->identity->refresh($peer->actor);
        $type = $message['type'];
        $payload = $message['payload'];
        if ($type === 'connection.pong') {
            Input::fields($payload, ['ping_id']);
            if ($peer->ping === null || $payload['ping_id'] !== $peer->ping) {
                throw new ApplicationError('INVALID_HEARTBEAT');
            }
            $peer->ping = null;
            $peer->pingAt = self::milliseconds() + self::HEARTBEAT_INTERVAL_MS;
            return;
        }
        $requestId = $message['request_id'] ?? throw new ApplicationError('VALIDATION_ERROR');
        if (($message['room_id'] ?? null) !== $peer->roomId) {
            throw new ApplicationError('FORBIDDEN', 403);
        }
        if ($type === 'room.sync.request') {
            Input::fields($payload, ['last_seen_version']);
            $seen = Input::integer($payload['last_seen_version'], 0, 1_000_000_000);
            $this->sendProjection($peer, $this->authority->sync($peer->id(), $seen, clientRequest: true), $requestId);
            return;
        }
        [$type, $payload] = self::canonical($message);
        $result = $this->authority->command($actor, $type, $peer->roomId, $payload, $requestId);
        $this->send($peer, $type === 'game.action' ? 'game.action.accepted' : 'command.accepted', $result, $requestId,
            $result['version'] ?? $result['state_version'] ?? $peer->version, $payload['hand_id'] ?? null);
    }

    private static function canonical(array $message): array
    {
        $type = match ($message['type']) {
            'room.leave.request' => 'room.leave',
            'room.pause.request' => 'room.pause',
            'room.resume.request' => 'room.resume',
            'game.action', 'room.ready' => $message['type'],
            default => throw new ApplicationError('VALIDATION_ERROR'),
        };
        $required = match ($type) {
            'game.action' => ['hand_id' => 'id', 'turn_id' => 'id', 'action' => 'tag'],
            'room.ready' => ['ready' => 'bool'],
            default => [],
        };
        $optional = match ($type) {
            'game.action' => ['target_round_total' => 'target', 'timer_generation' => 'generation'],
            'room.pause' => ['reason' => 'reason', 'expected_version' => 'version'],
            default => ['expected_version' => 'version'],
        };
        $params = $message['payload'];
        foreach (['expected_version', 'hand_id', 'turn_id'] as $field) {
            if (!array_key_exists($field, $message)) {
                continue;
            }
            if (array_key_exists($field, $params) && $params[$field] !== $message[$field]) {
                throw new ApplicationError('VALIDATION_ERROR');
            }
            $params[$field] = $message[$field];
        }
        if ($type === 'game.action' && array_key_exists('expected_version', $params)) {
            Input::integer($params['expected_version'], 1, 1_000_000_000);
            unset($params['expected_version']);
        }
        $params = RoomRoute::normalize($params, $required, $optional);
        if ($type === 'room.leave') {
            $params['leave_room'] = true;
        }
        return [$type, $params];
    }

    private static function decode(#[\SensitiveParameter] string $data): array
    {
        if (strlen($data) > self::MAX_FRAME) {
            throw new ApplicationError('REQUEST_TOO_LARGE', 413);
        }
        try {
            $object = json_decode($data, false, 12, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (\JsonException) {
            throw new ApplicationError('VALIDATION_ERROR');
        }
        $message = Input::object($object);
        Input::fields($message, ['type', 'payload'], ['room_id', 'request_id', 'hand_id', 'turn_id', 'expected_version', 'sent_at']);
        $message['type'] = Input::text($message['type'], 48);
        $message['payload'] = Input::object($message['payload']);
        if (isset($message['request_id']) && (!is_string($message['request_id'])
            || preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{0,127}$/D', $message['request_id']) !== 1)) {
            throw new ApplicationError('VALIDATION_ERROR');
        }
        return $message;
    }

    private function publish(string $roomId): void
    {
        foreach ($this->peers as $peer) {
            if ($peer->roomId !== $roomId || $peer->actor === null) {
                continue;
            }
            try {
                $projection = $this->authority->sync($peer->id(), $peer->version);
                $this->sendProjection($peer, $projection, null);
            } catch (ApplicationError $error) {
                if (in_array($error->status, [401, 403, 404], true)) {
                    $this->close($peer, $error->status === 404 ? 4010 : 4003);
                }
            } catch (\Throwable) {
                $this->close($peer, 1011);
            }
        }
    }

    private function sendProjection(WebSocketPeer $peer, array $projection, ?string $requestId): void
    {
        $this->identity->refresh($peer->actor);
        $payload = $projection['payload'];
        if ($projection['type'] === 'room.events' && count($payload['batches']) > 1
            && strlen(json_encode($payload, JSON_THROW_ON_ERROR)) > self::MAX_SEND_BUFFER - 4096) {
            $projection = ['type' => 'room.snapshot', 'payload' => $this->authority->snapshot($peer->actor, $peer->roomId)];
            $payload = $projection['payload'];
        }
        $version = $projection['version'] ?? $payload['version'] ?? $payload['state_version'] ?? $peer->version;
        if ($requestId === null && $version <= $peer->version && $projection['type'] !== 'room.snapshot') {
            return;
        }
        $peer->version = $version;
        $this->send($peer, $projection['type'], $payload, $requestId, $version, $payload['hand_id'] ?? null);
        $batch = ($payload['batches'] ?? []) === [] ? [] : $payload['batches'][array_key_last($payload['batches'])];
        if (($payload['status'] ?? $batch['status'] ?? null) === 'closed') {
            $this->close($peer, 4010);
        }
    }

    private function send(WebSocketPeer $peer, string $type, array $payload, ?string $requestId = null, ?int $version = null,
        ?string $handId = null): void
    {
        $data = ['type' => $type, 'event_id' => $this->ids->newId('event'),
            'server_time' => gmdate('Y-m-d\TH:i:s\Z', $this->clock->now()), 'payload' => (object) $payload];
        foreach (['request_id' => $requestId, 'room_id' => $peer->roomId, 'version' => $version, 'hand_id' => $handId] as $key => $value) {
            if ($value !== null) {
                $data[$key] = $value;
            }
        }
        $frame = json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        if (strlen($frame) > self::MAX_SEND_BUFFER - 14
            || $peer->socket->getSendBufferQueueSize() + strlen($frame) > self::MAX_SEND_BUFFER - 14
            || $peer->socket->send($frame) === false) {
            $peer->socket->destroy();
        } elseif ($this->observeMetrics) {
            $this->peakSendBuffer = max($this->peakSendBuffer, $peer->socket->getSendBufferQueueSize());
            $this->peakFrameBytes = max($this->peakFrameBytes, strlen($frame));
        }
    }

    private function reject(WebSocketPeer $peer, ApplicationError $error, ?string $requestId): void
    {
        $version = $error->details['current_version'] ?? null;
        $payload = ['code' => $error->errorCode, 'message' => '无法完成实时请求。'];
        if (is_int($version)) {
            $payload['current_version'] = $version;
        }
        $this->send($peer, 'command.rejected', $payload, $requestId, $peer->version);
        if ($error->status === 429) {
            $this->close($peer, 4008);
        } elseif ($peer->actor === null || $error->status === 401) {
            $this->close($peer, $peer->actor === null ? 4001 : 4003);
        }
    }

    private function limit(WebSocketPeer $peer): void
    {
        $seconds = intdiv(self::milliseconds(), 1000);
        if ($peer->rateWindow !== $seconds) {
            $peer->rateWindow = $seconds;
            $peer->messages = 0;
        }
        if (++$peer->messages > self::MAX_MESSAGES_PER_SECOND) {
            throw new ApplicationError('RATE_LIMITED', 429);
        }
    }

    private function close(WebSocketPeer $peer, int $code): void
    {
        if ($peer->upgraded) {
            $peer->socket->websocketType = "\x88";
            $peer->socket->close(pack('n', $code));
        } else {
            $peer->socket->close();
        }
    }

    private function disconnected(TcpConnection $socket): void
    {
        $peer = $this->peers[$socket->id] ?? null;
        unset($this->peers[$socket->id]);
        if ($peer?->actor !== null) {
            try {
                $this->authority->disconnect($peer->id());
            } catch (\Throwable) {
                // The periodic authority sweep still retires revoked or expired sessions.
            }
        }
    }

    private static function milliseconds(): int
    {
        return intdiv(hrtime(true), 1_000_000);
    }
}
