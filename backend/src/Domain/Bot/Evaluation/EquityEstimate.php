<?php

declare(strict_types=1);

namespace MetPoker\Domain\Bot\Evaluation;

final readonly class EquityEstimate
{
    public int $samples;
    public float $winRate;
    public float $equity;

    public function __construct(
        public int $wins,
        public int $ties,
        public int $losses,
        public float $tieShare,
    ) {
        $this->samples = $wins + $ties + $losses;
        if ($wins < 0 || $ties < 0 || $losses < 0 || $this->samples < 1
            || !is_finite($tieShare) || $tieShare < 0.0 || $tieShare > $ties / 2) {
            throw new \InvalidArgumentException('Invalid Monte Carlo result counts or tie share.');
        }
        $this->winRate = $wins / $this->samples;
        $this->equity = ($wins + $tieShare) / $this->samples;
    }
}
