<?php

declare(strict_types=1);

namespace MetPoker\Infrastructure\Realtime;

use MetPoker\Application\ApplicationError;
use MetPoker\Application\Identity\AuthService;
use MetPoker\Application\Realtime\RoomAuthority;
use Workerman\Connection\TcpConnection;
use Workerman\Timer;
use Workerman\Worker;

final class BridgeServer
{
    private const ROOM_COMMANDS = [
        'room.create', 'room.join', 'room.config', 'room.seat', 'room.leave', 'room.bot.add', 'room.bot.remove',
        'room.buy_in', 'room.pause', 'room.resume', 'room.close', 'room.ready', 'room.ws_ticket',
    ];
    private bool $draining = false;

    public function __construct(
        private readonly BridgeCodec $codec,
        private readonly AuthService $auth,
        private readonly RoomAuthority $authority,
    ) {
    }

    public function listen(string $address): void
    {
        $listener = new Worker('text://' . $address);
        $listener->name = 'metpoker-private-ipc';
        $listener->onConnect = static function (TcpConnection $socket): void {
            if ($socket->getRemoteIp() !== '127.0.0.1' || count($socket->worker->connections) > 128) {
                $socket->close();
                return;
            }
            $socket->maxPackageSize = BridgeCodec::MAX_FRAME;
            $socket->maxSendBufferSize = BridgeCodec::MAX_FRAME;
            $socket->context->deadlineTimer = Timer::delay(2.0, $socket->close(...));
        };
        $listener->onMessage = $this->receive(...);
        $listener->onClose = static function (TcpConnection $socket): void {
            if (isset($socket->context->deadlineTimer)) {
                Timer::del($socket->context->deadlineTimer);
            }
        };
        $listener->listen();
    }

    public function isDraining(): bool
    {
        return $this->draining;
    }

    private function receive(TcpConnection $socket, #[\SensitiveParameter] string $frame): void
    {
        if (isset($socket->context->requestReceived)) {
            $socket->close();
            return;
        }
        $socket->context->requestReceived = true;
        try {
            $message = $this->codec->open('request', $frame);
            if (!is_string($message['id'] ?? null) || preg_match('/^[a-f0-9]{32}$/D', $message['id']) !== 1) {
                throw new \UnexpectedValueException('Invalid request correlation.');
            }
        } catch (\Throwable) {
            $socket->close();
            return;
        }

        try {
            $data = $this->dispatch($message);
            $reply = ['ok' => true, 'data' => $data];
        } catch (ApplicationError $error) {
            $reply = ['ok' => false, 'code' => $error->errorCode, 'status' => $error->status,
                'details' => array_intersect_key($error->details, array_flip(['retry_after', 'current_version', 'minimum', 'maximum']))];
        } catch (\Throwable) {
            $reply = ['ok' => false, 'code' => 'INTERNAL_ERROR', 'status' => 500];
        }
        try {
            $socket->close($this->codec->seal('response', ['id' => $message['id'], ...$reply]));
        } catch (\Throwable) {
            $socket->close();
        }
    }

    private function dispatch(#[\SensitiveParameter] array $message): array
    {
        $now = time();
        if (!is_int($message['expires_at'] ?? null) || $message['expires_at'] < $now || $message['expires_at'] > $now + 4
            || !is_string($message['type'] ?? null)) {
            throw new ApplicationError('VALIDATION_ERROR');
        }
        $type = $message['type'];
        if (in_array($type, ['authority.status', 'authority.drain'], true)) {
            if (count($message) !== 3) {
                throw new ApplicationError('VALIDATION_ERROR');
            }
            if ($type === 'authority.drain') {
                $this->authority->stopAccepting();
                $this->draining = true;
            }
            return ['ready' => !$this->draining, 'drained' => $this->authority->drainComplete(), 'pid' => getmypid()];
        }
        if (array_diff(array_keys($message), ['id', 'expires_at', 'type', 'room_id', 'payload', 'request_id', 'kind', 'session_id', 'credential']) !== []
            || !is_string($message['request_id'] ?? null)
            || preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{0,127}$/D', $message['request_id']) !== 1
            || !($message['payload'] ?? null) instanceof \stdClass
            || !in_array($message['kind'] ?? null, ['authenticated', 'guest'], true)
            || !is_string($message['credential'] ?? null) || !is_string($message['session_id'] ?? null)) {
            throw new ApplicationError('VALIDATION_ERROR');
        }
        $guest = $message['kind'] === 'guest';
        $actor = $this->auth->principal($guest ? null : $message['credential'], $guest ? $message['credential'] : null, touchSession: false);
        if ($actor?->kind !== $message['kind'] || $actor->sessionId !== $message['session_id']) {
            throw new ApplicationError('AUTH_REQUIRED', 401);
        }
        $id = $message['room_id'] ?? null;
        if (($id !== null && (!is_string($id) || strlen($id) > 128))
            || ($id === null && !in_array($type, ['room.create', 'room.admin.list'], true))) {
            throw new ApplicationError('VALIDATION_ERROR');
        }
        return match (true) {
            $type === 'room.summary' => $this->authority->summary($actor, $id),
            $type === 'room.hand.presentation' => $this->authority->settlementPresentation($actor, $id, $message['payload']->hand_id),
            $type === 'room.bot.directory' => $this->authority->botDirectory($actor, $id),
            $type === 'room.seat.receipt' => $this->authority->seatReceipt($actor, $id, $message['payload']->request_id),
            $type === 'room.admin.list' => $this->authority->listRooms($actor),
            in_array($type, self::ROOM_COMMANDS, true) => $this->authority->command(
                $actor, $type, $id, (array) $message['payload'], $message['request_id'],
            ),
            default => throw new ApplicationError('RESOURCE_NOT_FOUND', 404),
        };
    }
}
