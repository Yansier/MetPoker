<?php

declare(strict_types=1);

namespace MetPoker\Domain\Bot\Profile;

final readonly class BotProfile
{
    public BotDifficultySettings $tuning;

    public function __construct(
        public BotPersonality $personality,
        public BotDifficulty $difficulty,
        public BotStrategyParameters $parameters,
    ) {
        $this->tuning = BotDifficultySettings::forDifficulty($difficulty);
    }

    public static function defaults(BotPersonality $personality, BotDifficulty $difficulty): self
    {
        return new self($personality, $difficulty, BotStrategyParameters::defaults($personality));
    }
}
