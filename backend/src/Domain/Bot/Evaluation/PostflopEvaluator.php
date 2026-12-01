<?php

declare(strict_types=1);

namespace MetPoker\Domain\Bot\Evaluation;

use MetPoker\Domain\Bot\Context\BotDecisionContext;
use MetPoker\Domain\Poker\Card\Card;
use MetPoker\Domain\Poker\HandEvaluation\HandCategory;
use MetPoker\Domain\Poker\HandEvaluation\HandEvaluator;
use MetPoker\Domain\Poker\HandEvaluation\HandRank;

final class PostflopEvaluator
{
    public function __construct(private readonly HandEvaluator $evaluator = new HandEvaluator())
    {
    }

    public function evaluate(BotDecisionContext $context): PostflopAssessment
    {
        $board = $context->board;
        $remaining = 5 - count($board);
        if ($remaining < 0 || $remaining > 2) {
            throw new \InvalidArgumentException('Postflop evaluation requires three to five community cards.');
        }

        $cards = [...$board, ...$context->holeCards];
        $rank = $this->evaluator->evaluate($cards);
        $publicRank = $remaining === 0 ? $this->evaluator->evaluate($board) : null;
        $publicRanks = $this->ranks($board);
        $privateRanks = $this->ranks($context->holeCards);
        $allRanks = $this->ranks($cards);
        $publicRankCounts = array_count_values($publicRanks);
        $privateStrength = $this->improvesMadeValue($rank, $publicRank, $publicRankCounts, $privateRanks);
        $improvesBoard = $publicRank === null
            ? $privateStrength
            : $rank->compareTo($publicRank) > 0;
        $pairPosition = $rank->category === HandCategory::OnePair && $privateStrength
            ? $this->pairPosition($rank->tieBreak[0], $publicRanks)
            : null;

        $boardPaired = max($publicRankCounts) >= 2;
        $boardFlushThreat = max($this->suitCounts($board)) >= 3;
        $boardStraightThreat = $this->boardSupportsStraight($publicRanks);
        $flushDraw = $remaining > 0 && $rank->category->value < HandCategory::Flush->value
            && $this->hasPrivateFlushDraw($cards, $context->holeCards);
        [$openEnded, $straightOutRanks] = $remaining > 0 && $rank->category->value < HandCategory::Straight->value
            ? $this->straightDraw($allRanks, $publicRanks)
            : [false, 0];
        $gutshot = $straightOutRanks > 0 && !$openEnded;

        $strength = $this->madeStrength($rank, $privateStrength, $pairPosition, $privateRanks, $publicRanks);
        $drawWeight = $remaining === 2 ? 1.0 : 0.68;
        $strength += $drawWeight * (($flushDraw ? 0.12 : 0.0) + match (true) {
            $openEnded || $straightOutRanks >= 2 => 0.10,
            $gutshot => 0.05,
            default => 0.0,
        });
        $strength -= $boardPaired && $rank->category->value < HandCategory::ThreeOfAKind->value ? 0.025 : 0.0;
        $strength -= $boardFlushThreat && $rank->category->value < HandCategory::Flush->value ? 0.045 : 0.0;
        $strength -= $boardStraightThreat && $rank->category->value < HandCategory::Straight->value ? 0.025 : 0.0;
        $strength -= 0.018 * max(0, $context->opponentCount() - 1);

        return new PostflopAssessment(
            $rank,
            max(0.0, min(1.0, $strength)),
            $improvesBoard,
            $pairPosition,
            $flushDraw,
            $openEnded,
            $gutshot,
            $straightOutRanks,
            $boardPaired,
            $boardFlushThreat,
            $boardStraightThreat,
            $remaining,
        );
    }

    /** @param array<int, int> $publicCounts @param list<int> $privateRanks */
    private function improvesMadeValue(
        HandRank $rank,
        ?HandRank $publicRank,
        array $publicCounts,
        array $privateRanks,
    ): bool {
        if ($publicRank !== null) {
            if ($rank->category !== $publicRank->category) {
                return true;
            }
            $decidingRanks = match ($rank->category) {
                HandCategory::HighCard, HandCategory::Flush => 5,
                HandCategory::TwoPair, HandCategory::FullHouse => 2,
                default => 1,
            };
            return array_slice($rank->tieBreak, 0, $decidingRanks)
                !== array_slice($publicRank->tieBreak, 0, $decidingRanks);
        }

        $madeRank = $rank->tieBreak[0];
        return match ($rank->category) {
            HandCategory::HighCard => $madeRank > max(array_keys($publicCounts)),
            HandCategory::OnePair => ($publicCounts[$madeRank] ?? 0) < 2,
            HandCategory::TwoPair => ($publicCounts[$madeRank] ?? 0) < 2
                || ($publicCounts[$rank->tieBreak[1]] ?? 0) < 2,
            HandCategory::ThreeOfAKind => ($publicCounts[$madeRank] ?? 0) < 3,
            HandCategory::FourOfAKind => in_array($madeRank, $privateRanks, true),
            default => true,
        };
    }

    /** @param list<int> $publicRanks */
    private function pairPosition(int $pairRank, array $publicRanks): PairPosition
    {
        return match (true) {
            $pairRank > max($publicRanks) => PairPosition::Overpair,
            $pairRank === max($publicRanks) => PairPosition::Top,
            $pairRank <= min($publicRanks) => PairPosition::Low,
            default => PairPosition::Middle,
        };
    }

    /** @param list<int> $privateRanks @param list<int> $publicRanks */
    private function madeStrength(
        HandRank $rank,
        bool $privateStrength,
        ?PairPosition $pairPosition,
        array $privateRanks,
        array $publicRanks,
    ): float {
        if (!$privateStrength && $rank->category !== HandCategory::HighCard) {
            // A public made hand is shared. A useful overcard can still provide a kicker.
            return max($privateRanks) > max($publicRanks) ? 0.33 : 0.25;
        }

        return match ($rank->category) {
            HandCategory::HighCard => 0.17 + (max($privateRanks) - 2) / 100,
            HandCategory::OnePair => match ($pairPosition) {
                PairPosition::Overpair => 0.64,
                PairPosition::Top => 0.58,
                PairPosition::Middle => 0.48,
                PairPosition::Low => 0.39,
                null => 0.29,
            },
            HandCategory::TwoPair => 0.72,
            HandCategory::ThreeOfAKind => 0.79,
            HandCategory::Straight => 0.84,
            HandCategory::Flush => 0.88,
            HandCategory::FullHouse => 0.94,
            HandCategory::FourOfAKind => 0.97,
            HandCategory::StraightFlush => 0.995,
        };
    }

    /** @param list<Card> $cards @return list<int> */
    private function ranks(array $cards): array
    {
        return array_map(static fn (Card $card): int => $card->rank->value, $cards);
    }

    /** @param list<Card> $cards @return array<string, int> */
    private function suitCounts(array $cards): array
    {
        return array_count_values(array_map(static fn (Card $card): string => $card->suit->value, $cards));
    }

    /** @param list<Card> $cards @param list<Card> $hole */
    private function hasPrivateFlushDraw(array $cards, array $hole): bool
    {
        $counts = $this->suitCounts($cards);
        return ($counts[$hole[0]->suit->value] ?? 0) === 4 || ($counts[$hole[1]->suit->value] ?? 0) === 4;
    }

    /** @param list<int> $publicRanks */
    private function boardSupportsStraight(array $publicRanks): bool
    {
        $public = $this->withLowAce($publicRanks);
        for ($first = 1; $first <= 10; ++$first) {
            if (count(array_intersect(range($first, $first + 4), $public)) >= 3) {
                return true;
            }
        }
        return false;
    }

    /** @param list<int> $ranks @param list<int> $publicRanks @return array{bool, int} */
    private function straightDraw(array $ranks, array $publicRanks): array
    {
        $visible = $this->withLowAce($ranks);
        $public = $this->withLowAce($publicRanks);
        $privateOnly = array_diff($visible, $public);
        $outs = [];

        for ($first = 1; $first <= 10; ++$first) {
            $window = range($first, $first + 4);
            $missing = array_values(array_diff($window, $visible));
            if (count($missing) === 1 && array_intersect($window, $privateOnly) !== []) {
                $outs[$missing[0] === 1 ? 14 : $missing[0]] = true;
            }
        }

        for ($first = 2; $first <= 10; ++$first) {
            $run = range($first, $first + 3);
            $lowerEnd = $first === 2 ? 14 : $first - 1;
            if (isset($outs[$lowerEnd], $outs[$first + 4])
                && array_diff($run, $visible) === [] && array_intersect($run, $privateOnly) !== []) {
                return [true, count($outs)];
            }
        }
        return [false, count($outs)];
    }

    /** @param list<int> $ranks @return list<int> */
    private function withLowAce(array $ranks): array
    {
        return in_array(14, $ranks, true) ? [...$ranks, 1] : $ranks;
    }
}
