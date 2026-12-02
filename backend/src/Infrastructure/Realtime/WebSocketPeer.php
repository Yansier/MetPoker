<?php

declare(strict_types=1);

namespace MetPoker\Infrastructure\Realtime;

use MetPoker\Application\Identity\Principal;
use Workerman\Connection\TcpConnection;

/** Address book state for a single transport connection, never a room participant record. */
final class WebSocketPeer
{
    public ?Principal $actor = null;
    public ?string $roomId = null;
    public int $version = 0;
    public bool $upgraded = false;
    public int $rateWindow = 0;
    public int $messages = 0;
    public ?string $ping = null;
    public int $pingAt;

    public function __construct(public readonly TcpConnection $socket, public readonly int $authenticateBy)
    {
        $this->pingAt = $authenticateBy;
    }

    public function id(): string
    {
        return 'ws:' . $this->socket->id;
    }
}
