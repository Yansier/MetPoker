<?php

declare(strict_types=1);

namespace MetPoker\Domain\Bot\Evaluation;

use MetPoker\Domain\Bot\Context\BotDecisionContext;
use MetPoker\Domain\Poker\Game\HandPhase;

final class PreflopEvaluator
{
    /** A bounded strategy score rather than a probability of winning. */
    public function evaluate(BotDecisionContext $context): float
    {
        if ($context->phase !== HandPhase::Preflop) {
            throw new \InvalidArgumentException('Preflop evaluation requires a preflop context.');
        }

        [$first, $second] = $context->holeCards;
        $high = max($first->rank->value, $second->rank->value);
        $low = min($first->rank->value, $second->rank->value);
        $gap = $high - $low;
        $suited = $first->suit === $second->suit;

        if ($gap === 0) {
            $score = 0.49 + 0.49 * ($high - 2) / 12;
            $speculative = $high <= 7;
        } else {
            $score = 0.12 + 0.36 * ($high - 2) / 12 + 0.23 * ($low - 2) / 12;
            $score += match ($gap) {
                1 => 0.095,
                2 => 0.050,
                3 => 0.020,
                default => 0.0,
            };
            if ($suited) {
                $score += 0.065;
            }
            if ($low >= 10) {
                $score += 0.08;
            } elseif ($high === 14 && $low <= 7 && !$suited) {
                $score -= 0.045;
            }
            $speculative = $low <= 9 && ($gap <= 3 || $suited);
        }

        if ($gap !== 0 || $high <= 7) {
            $score -= 0.010 * max(0, $context->opponentCount() - 1);
        }
        if ($speculative && $context->effectiveStack() < 12 * $context->bigBlind) {
            $score -= 0.035;
        }
        return max(0.0, min(1.0, $score));
    }
}
