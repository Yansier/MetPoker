<?php

declare(strict_types=1);

namespace MetPoker\Domain\Bot\Evaluation;

use MetPoker\Domain\Bot\Context\BotDecisionContext;
use MetPoker\Domain\Poker\HandEvaluation\HandEvaluator;

/** Uniformly samples each live opponent's unknown hand, ignoring action-conditioned ranges. */
final class EquityEstimator
{
    public const MAX_SAMPLES = 64;

    public function __construct(
        private readonly HandEvaluator $evaluator = new HandEvaluator(),
        private readonly UnknownCardSampler $cards = new UnknownCardSampler(),
    ) {
    }

    public function estimate(BotDecisionContext $context, int $samples): EquityEstimate
    {
        if ($samples < 1 || $samples > self::MAX_SAMPLES) {
            throw new \InvalidArgumentException('The sample budget must be between 1 and 64.');
        }
        $opponents = $context->opponentCount();
        $missingBoardCards = 5 - count($context->board);
        if ($opponents < 1 || $opponents > 8 || $missingBoardCards < 0) {
            throw new \InvalidArgumentException('Invalid number of opponents or public cards for equity estimation.');
        }

        $pool = $this->cards->pool([...$context->holeCards, ...$context->board]);
        $fixedRank = $missingBoardCards === 0
            ? $this->evaluator->evaluate([...$context->holeCards, ...$context->board])
            : null;
        $wins = $ties = $losses = 0;
        $tieShare = 0.0;

        for ($trial = 0; $trial < $samples; ++$trial) {
            $deal = $this->cards->sample($pool, $missingBoardCards + 2 * $opponents, $context->samplingRandom);
            $board = [...$context->board, ...array_slice($deal, 0, $missingBoardCards)];
            $hero = $fixedRank ?? $this->evaluator->evaluate([...$context->holeCards, ...$board]);
            $tiedPlayers = 1;

            for ($opponent = 0; $opponent < $opponents; ++$opponent) {
                $offset = $missingBoardCards + 2 * $opponent;
                $other = $this->evaluator->evaluate([$deal[$offset], $deal[$offset + 1], ...$board]);
                $comparison = $other->compareTo($hero);
                if ($comparison > 0) {
                    ++$losses;
                    continue 2;
                }
                if ($comparison === 0) {
                    ++$tiedPlayers;
                }
            }

            if ($tiedPlayers === 1) {
                ++$wins;
            } else {
                ++$ties;
                $tieShare += 1 / $tiedPlayers;
            }
        }

        return new EquityEstimate($wins, $ties, $losses, $tieShare);
    }
}
