<?php

declare(strict_types=1);

namespace MetPoker\Domain\Bot\Profile;

final readonly class BotDifficultySettings
{
    private function __construct(
        public float $positionWeight,
        public float $potOddsWeight,
        public float $effectiveStackWeight,
        public float $equityWeight,
        public float $sizingAdjustment,
        public float $suboptimalProbability,
        public int $equitySamples,
    ) {
    }

    public static function forDifficulty(BotDifficulty $difficulty): self
    {
        return match ($difficulty) {
            BotDifficulty::Easy => new self(0.025, 0.20, 0.02, 0.0, 0.0, 0.10, 0),
            BotDifficulty::Normal => new self(0.09, 0.62, 0.09, 0.25, 0.08, 0.025, 8),
            BotDifficulty::Hard => new self(0.17, 1.20, 0.15, 0.43, 0.17, 0.0, 20),
        };
    }
}
