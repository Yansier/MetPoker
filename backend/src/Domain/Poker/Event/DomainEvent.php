<?php

declare(strict_types=1);

namespace MetPoker\Domain\Poker\Event;

final class DomainEvent
{
    /** @param array<string, mixed> $payload */
    public function __construct(
        public readonly string $type,
        public readonly array $payload,
        public readonly ?string $privateForPlayerId = null,
    ) {
    }
}
