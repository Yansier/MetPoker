<?php

declare(strict_types=1);

namespace MetPoker\Domain\Poker\HandEvaluation;

use MetPoker\Domain\Poker\Card\Card;

final class HandEvaluator
{
    /** @param list<Card> $cards */
    public function evaluate(array $cards): HandRank
    {
        $count = count($cards);
        if ($count < 5 || $count > 7) {
            throw new \InvalidArgumentException('Hand evaluation requires five, six, or seven cards.');
        }

        $codes = array_map(static fn (Card $card): string => $card->code(), $cards);
        if (count(array_unique($codes)) !== $count) {
            throw new \InvalidArgumentException('Hand evaluation cannot contain duplicate cards.');
        }

        $best = null;
        foreach ($this->combinations($cards, 5) as $combination) {
            $candidate = $this->evaluateFive($combination);
            if ($best === null || $candidate->compareTo($best) > 0) {
                $best = $candidate;
            }
        }

        return $best ?? throw new \LogicException('No five-card combination was generated.');
    }

    /** @param list<Card> $cards */
    private function evaluateFive(array $cards): HandRank
    {
        usort($cards, static fn (Card $left, Card $right): int =>
            [$right->rank->value, $right->suit->value] <=> [$left->rank->value, $left->suit->value]
        );

        $ranks = array_map(static fn (Card $card): int => $card->rank->value, $cards);
        $counts = array_count_values($ranks);
        $groups = [];
        foreach ($counts as $rank => $count) {
            $groups[] = ['rank' => (int) $rank, 'count' => $count];
        }
        usort($groups, static fn (array $left, array $right): int =>
            [$right['count'], $right['rank']] <=> [$left['count'], $left['rank']]
        );

        $flush = count(array_unique(array_map(static fn (Card $card): string => $card->suit->value, $cards))) === 1;
        $straightHigh = $this->straightHigh($ranks);

        if ($flush && $straightHigh !== null) {
            return new HandRank(HandCategory::StraightFlush, [$straightHigh], $this->straightCards($cards, $straightHigh));
        }

        if ($groups[0]['count'] === 4) {
            return new HandRank(HandCategory::FourOfAKind, [$groups[0]['rank'], $groups[1]['rank']], $cards);
        }

        if ($groups[0]['count'] === 3 && $groups[1]['count'] === 2) {
            return new HandRank(HandCategory::FullHouse, [$groups[0]['rank'], $groups[1]['rank']], $cards);
        }

        if ($flush) {
            return new HandRank(HandCategory::Flush, $ranks, $cards);
        }

        if ($straightHigh !== null) {
            return new HandRank(HandCategory::Straight, [$straightHigh], $this->straightCards($cards, $straightHigh));
        }

        if ($groups[0]['count'] === 3) {
            $kickers = array_values(array_filter($ranks, static fn (int $rank): bool => $rank !== $groups[0]['rank']));
            return new HandRank(HandCategory::ThreeOfAKind, [$groups[0]['rank'], ...$kickers], $cards);
        }

        if ($groups[0]['count'] === 2 && $groups[1]['count'] === 2) {
            $highPair = max($groups[0]['rank'], $groups[1]['rank']);
            $lowPair = min($groups[0]['rank'], $groups[1]['rank']);
            $kicker = $groups[2]['rank'];
            return new HandRank(HandCategory::TwoPair, [$highPair, $lowPair, $kicker], $cards);
        }

        if ($groups[0]['count'] === 2) {
            $kickers = array_values(array_filter($ranks, static fn (int $rank): bool => $rank !== $groups[0]['rank']));
            return new HandRank(HandCategory::OnePair, [$groups[0]['rank'], ...$kickers], $cards);
        }

        return new HandRank(HandCategory::HighCard, $ranks, $cards);
    }

    /** @param list<int> $ranks */
    private function straightHigh(array $ranks): ?int
    {
        $unique = array_values(array_unique($ranks));
        rsort($unique, SORT_NUMERIC);
        if ($unique === [14, 5, 4, 3, 2]) {
            return 5;
        }

        return count($unique) === 5 && $unique[0] - $unique[4] === 4 ? $unique[0] : null;
    }

    /** @param list<Card> $cards @return list<Card> */
    private function straightCards(array $cards, int $high): array
    {
        if ($high === 5) {
            usort($cards, static fn (Card $left, Card $right): int =>
                (($right->rank->value === 14 ? 1 : $right->rank->value)
                    <=> ($left->rank->value === 14 ? 1 : $left->rank->value))
            );
        }

        return $cards;
    }

    /**
     * @template T
     * @param list<T> $items
     * @return list<list<T>>
     */
    private function combinations(array $items, int $choose): array
    {
        if ($choose === 0) {
            return [[]];
        }
        if (count($items) < $choose) {
            return [];
        }

        $result = [];
        $head = array_shift($items);
        foreach ($this->combinations($items, $choose - 1) as $tail) {
            $result[] = [$head, ...$tail];
        }
        foreach ($this->combinations($items, $choose) as $tail) {
            $result[] = $tail;
        }

        return $result;
    }
}
