<?php

declare(strict_types=1);

namespace MetPoker\Application\Identity;

final readonly class Principal
{
    public function __construct(
        public string $kind,
        public string $sessionId,
        public string $principalId,
        public ?string $accountId,
        public ?string $playerId,
        public ?string $role,
        public string $csrfHash,
        public ?int $reauthenticatedAt,
        public int $expiresAt,
    ) {
    }
}
