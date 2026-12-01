<?php

declare(strict_types=1);

namespace MetPoker\Domain\Bot\Profile;

final readonly class BotStrategyParameters
{
    public function __construct(
        public float $entryThreshold,
        public float $callThreshold,
        public float $aggression,
        public float $raiseTendency,
        public float $foldPressure,
        public float $valueBet,
        public float $bluff,
        public float $semiBluff,
        public float $potFraction,
    ) {
        foreach (get_object_vars($this) as $name => $value) {
            $minimum = $name === 'potFraction' ? 0.25 : 0.0;
            if (!is_finite($value) || $value < $minimum || $value > 1.0) {
                throw new \InvalidArgumentException("Bot parameter {$name} is outside its valid interval.");
            }
        }
    }

    public static function defaults(BotPersonality $personality): self
    {
        return match ($personality) {
            BotPersonality::TightPassive => new self(0.57, 0.60, 0.16, 0.15, 0.84, 0.26, 0.025, 0.10, 0.34),
            BotPersonality::TightAggressive => new self(0.55, 0.54, 0.79, 0.80, 0.62, 0.83, 0.20, 0.57, 0.63),
            BotPersonality::LoosePassive => new self(0.35, 0.39, 0.18, 0.17, 0.25, 0.33, 0.06, 0.23, 0.39),
            BotPersonality::LooseAggressive => new self(0.37, 0.44, 0.90, 0.88, 0.29, 0.84, 0.34, 0.78, 0.70),
            BotPersonality::Bluffer => new self(0.46, 0.49, 0.79, 0.70, 0.47, 0.71, 0.68, 0.83, 0.73),
            BotPersonality::Balanced => new self(0.47, 0.49, 0.62, 0.64, 0.48, 0.75, 0.19, 0.55, 0.55),
        };
    }
}
