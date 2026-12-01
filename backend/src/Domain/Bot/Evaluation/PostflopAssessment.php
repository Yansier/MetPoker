<?php

declare(strict_types=1);

namespace MetPoker\Domain\Bot\Evaluation;

use MetPoker\Domain\Poker\HandEvaluation\HandRank;

final readonly class PostflopAssessment
{
    public function __construct(
        public HandRank $rank,
        public float $strength,
        public bool $improvesBoard,
        public ?PairPosition $madePairPosition,
        public bool $flushDraw,
        public bool $openEnded,
        public bool $gutshot,
        public int $straightOutRanks,
        public bool $boardPaired,
        public bool $boardFlushThreat,
        public bool $boardStraightThreat,
        public int $remainingBoardCards,
    ) {
    }
}
