<?php

declare(strict_types=1);

namespace MetPoker\Domain\Poker\Event;

final class DomainEvent implements \JsonSerializable
{
    /** @param array<string, mixed> $payload */
    public function __construct(
        public readonly string $type,
        public readonly array $payload,
        public readonly ?string $privateForPlayerId = null,
    ) {
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        $payload = $this->payload;
        if ($this->type === 'all_in_cards_revealed') {
            $payload['players'] = (object) $payload['players'];
        }
        if ($this->type === 'hand_settled') {
            $payload['revealed_hole_cards'] = (object) $payload['revealed_hole_cards'];
        }
        return ['type' => $this->type, 'payload' => $payload, 'privateForPlayerId' => $this->privateForPlayerId];
    }
}
