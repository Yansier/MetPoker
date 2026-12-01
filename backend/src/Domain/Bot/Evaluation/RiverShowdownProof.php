<?php

declare(strict_types=1);

namespace MetPoker\Domain\Bot\Evaluation;

use MetPoker\Domain\Bot\Context\BotDecisionContext;
use MetPoker\Domain\Poker\Betting\ActionType;
use MetPoker\Domain\Poker\Game\HandPhase;
use MetPoker\Domain\Poker\HandEvaluation\HandCategory;

final class RiverShowdownProof
{
    /** Only proves hands in the top two categories. Null leaves the result unresolved. */
    public function classify(BotDecisionContext $context, PostflopAssessment $assessment): ?RiverShowdownBound
    {
        $category = $assessment->rank->category;
        if ($context->phase !== HandPhase::River
            || ($category !== HandCategory::StraightFlush && $category !== HandCategory::FourOfAKind)) {
            return null;
        }

        $straightFlushHigh = $this->opponentStraightFlushHigh($context);
        if ($category === HandCategory::StraightFlush) {
            $comparison = $assessment->rank->tieBreak[0] <=> $straightFlushHigh;
        } elseif ($straightFlushHigh > 0) {
            return null;
        } else {
            $comparison = $assessment->rank->tieBreak <=> $this->opponentQuadsKey($context);
        }

        return match ($comparison) {
            1 => RiverShowdownBound::GuaranteedWin,
            0 => $assessment->improvesBoard ? RiverShowdownBound::CannotLose : RiverShowdownBound::GuaranteedTie,
            default => null,
        };
    }

    /**
     * Lower bound on awards after the legal call for a hand dealt heads-up.
     * Counts only chips already matched after the call. A split pays at least
     * the integer half of that two-contributor pot.
     */
    public function guaranteedCallPayout(BotDecisionContext $context, PostflopAssessment $assessment): ?int
    {
        $call = $context->legal->actualCallAmount;
        if (count($context->players) !== 2 || $call <= 0 || !$context->legal->allows(ActionType::Call)) {
            return null;
        }
        $opponent = $context->players[0]->playerId === $context->playerId
            ? $context->players[1]
            : $context->players[0];
        if ($opponent->folded) {
            return null;
        }
        $bound = $this->classify($context, $assessment);
        if ($bound === null) {
            return null;
        }

        $matchedPerPlayer = min($context->hero()->netCommitted + $call, $opponent->netCommitted);
        return $bound === RiverShowdownBound::GuaranteedWin ? 2 * $matchedPerPlayer : $matchedPerPlayer;
    }

    private function opponentStraightFlushHigh(BotDecisionContext $context): int
    {
        $bySuit = [];
        foreach ($context->board as $card) {
            $bySuit[$card->suit->value][$card->rank->value] = true;
        }
        $blocked = [];
        foreach ($context->holeCards as $card) {
            $blocked[$card->suit->value][$card->rank->value] = true;
        }

        $best = 0;
        foreach ($bySuit as $suit => $boardRanks) {
            if (count($boardRanks) < 3) {
                continue;
            }
            // A straight flush must use at least three public cards and at most two unseen cards.
            for ($high = 14; $high >= 5 && $high > $best; --$high) {
                $missing = 0;
                for ($rank = $high - 4; $rank <= $high; ++$rank) {
                    $actualRank = $rank === 1 ? 14 : $rank;
                    if (isset($blocked[$suit][$actualRank])) {
                        continue 2;
                    }
                    if (!isset($boardRanks[$actualRank]) && ++$missing > 2) {
                        continue 2;
                    }
                }
                $best = $high;
                break;
            }
        }
        return $best;
    }

    /** @return array{int, int} Quad rank and kicker of the strongest possible opposing quads. */
    private function opponentQuadsKey(BotDecisionContext $context): array
    {
        $boardCounts = [];
        foreach ($context->board as $card) {
            $rank = $card->rank->value;
            $boardCounts[$rank] = ($boardCounts[$rank] ?? 0) + 1;
        }
        $heroCounts = [];
        foreach ($context->holeCards as $card) {
            $rank = $card->rank->value;
            $heroCounts[$rank] = ($heroCounts[$rank] ?? 0) + 1;
        }

        for ($quad = 14; $quad >= 2; --$quad) {
            $public = $boardCounts[$quad] ?? 0;
            if ($public < 2 || isset($heroCounts[$quad])) {
                continue;
            }
            for ($kicker = 14; $kicker >= 2; --$kicker) {
                if ($kicker === $quad) {
                    continue;
                }
                if (isset($boardCounts[$kicker]) || $public >= 3) {
                    // With a free hole slot, an off-board rank has at least two unblocked copies.
                    return [$quad, $kicker];
                }
            }
        }
        return [0, 0];
    }
}
