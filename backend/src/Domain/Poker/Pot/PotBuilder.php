<?php

declare(strict_types=1);

namespace MetPoker\Domain\Poker\Pot;

use MetPoker\Domain\Poker\Chip\ChipAmount;
use MetPoker\Domain\Poker\Exception\InvariantViolation;

final class PotBuilder
{
    /**
     * Builds raw contribution layers, then merges adjacent layers that have the
     * same set of eligible players. Folded chips remain in every applicable layer.
     * Unmatched commitments must already have been returned by the caller.
     *
     * @param array<int|string, int> $netContributions
     * @param array<int|string, bool> $foldedByPlayer
     * @return list<SettlementPot>
     */
    public function build(array $netContributions, array $foldedByPlayer): array
    {
        if ($netContributions === []) {
            return [];
        }

        foreach ($netContributions as $playerId => $amount) {
            ChipAmount::assert($amount, "contribution for {$playerId}");
            if (!array_key_exists($playerId, $foldedByPlayer)) {
                throw new \InvalidArgumentException("Missing folded state for {$playerId}.");
            }
        }

        $caps = array_values(array_unique(array_filter($netContributions, static fn (int $amount): bool => $amount > 0)));
        sort($caps, SORT_NUMERIC);
        $lower = 0;
        $raw = [];

        foreach ($caps as $upper) {
            $contributors = [];
            $eligible = [];
            foreach ($netContributions as $playerId => $amount) {
                if ($amount >= $upper) {
                    $contributors[] = (string) $playerId;
                    if (!$foldedByPlayer[$playerId]) {
                        $eligible[] = (string) $playerId;
                    }
                }
            }
            if (count($contributors) < 2) {
                throw new InvariantViolation('A contribution layer has unreturned chips from a single contributor.');
            }
            if ($eligible === []) {
                throw new InvariantViolation('A contribution layer has no eligible winner.');
            }
            sort($contributors, SORT_STRING);
            sort($eligible, SORT_STRING);
            $amount = ChipAmount::multiply($upper - $lower, count($contributors));
            $raw[] = new ContributionLayer($lower, $upper, $amount, $contributors, $eligible);
            $lower = $upper;
        }

        $pots = [];
        foreach ($raw as $layer) {
            $lastIndex = count($pots) - 1;
            if ($lastIndex >= 0 && $pots[$lastIndex]->eligiblePlayerIds === $layer->eligiblePlayerIds) {
                $previous = $pots[$lastIndex];
                $pots[$lastIndex] = new SettlementPot(
                    ChipAmount::add($previous->amount, $layer->amount),
                    $previous->eligiblePlayerIds,
                    [...$previous->layers, $layer],
                );
                continue;
            }
            $pots[] = new SettlementPot($layer->amount, $layer->eligiblePlayerIds, [$layer]);
        }

        return $pots;
    }
}
