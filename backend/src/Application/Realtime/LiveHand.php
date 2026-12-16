<?php

declare(strict_types=1);

namespace MetPoker\Application\Realtime;

use MetPoker\Domain\Bot\Profile\BotProfile;
use MetPoker\Domain\Poker\Game\PokerHand;

/** One room's live hand and its independent action clock. Only GameService changes it. */
final class LiveHand
{
    public int $generation = 0;
    public ?int $deadlineMs = null;
    public ?int $deadlineUnixMs = null;
    public ?int $remainingMs = null;
    public ?int $observationUntilMs = null;
    public ?int $displayUntilMs = null;
    public int $observationRemainingMs = 0;
    public int $displayRemainingMs = 0;
    public int $durationMs = 0;
    public bool $manuallyPaused = false;
    public ?string $disconnectedPlayer = null;
    public ?int $disconnectExpiresMs = null;
    public bool $finishing = false;

    /** @param array<string, BotProfile> $botProfiles */
    public function __construct(
        public PokerHand $hand,
        public readonly array $botProfiles,
        public readonly int $humanActionMs,
        public readonly int $disconnectGraceMs,
        public readonly array $blindPlayers,
        public readonly int $observationMs,
        public readonly int $settlementMs,
        public HandPresentation $presentation,
    ) {
    }

    public function paused(): bool
    {
        return $this->manuallyPaused || $this->disconnectedPlayer !== null;
    }

    public function observationRemaining(int $now): int
    {
        return $this->observationUntilMs === null ? $this->observationRemainingMs : max(0, $this->observationUntilMs - $now);
    }

    public function displayRemaining(int $now): int
    {
        return $this->displayUntilMs === null ? $this->displayRemainingMs : max(0, $this->displayUntilMs - $now);
    }

    public function waitingForNextHand(int $now): bool
    {
        return $this->displayRemaining($now) > 0 || $this->observationRemaining($now) > 0;
    }
}
