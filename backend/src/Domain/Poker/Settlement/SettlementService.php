<?php

declare(strict_types=1);

namespace MetPoker\Domain\Poker\Settlement;

use MetPoker\Domain\Poker\Card\Card;
use MetPoker\Domain\Poker\Chip\ChipAmount;
use MetPoker\Domain\Poker\Exception\InvariantViolation;
use MetPoker\Domain\Poker\Game\EndReason;
use MetPoker\Domain\Poker\Game\PlayerState;
use MetPoker\Domain\Poker\HandEvaluation\HandEvaluator;
use MetPoker\Domain\Poker\HandEvaluation\HandRank;
use MetPoker\Domain\Poker\Pot\PotBuilder;
use MetPoker\Domain\Poker\Table\SeatOrder;

final class SettlementService
{
    public function __construct(
        private readonly PotBuilder $potBuilder = new PotBuilder(),
        private readonly HandEvaluator $evaluator = new HandEvaluator(),
    ) {
    }

    /**
     * @param array<string, PlayerState> $players
     * @param list<Card> $board
     */
    public function settle(
        string $handId,
        array $players,
        array $board,
        int $buttonSeat,
        EndReason $endReason,
        bool $revealAllEligible,
        ?string $showdownFirstPlayerId = null,
    ): SettlementResult {
        $contributions = [];
        $folded = [];
        $openingTotal = 0;
        foreach ($players as $playerId => $player) {
            $contributions[$playerId] = $player->netCommitted();
            $folded[$playerId] = $player->folded;
            $openingTotal = ChipAmount::add($openingTotal, $player->openingStack);
        }

        $pots = $this->potBuilder->build($contributions, $folded);
        $awards = [];
        $winnerIds = [];

        foreach ($pots as $pot) {
            [$potWinners, $ranks] = $this->winners($pot->eligiblePlayerIds, $players, $board, $endReason);
            $orderedWinners = $this->clockwiseWinners($potWinners, $players, $buttonSeat);
            $base = intdiv($pot->amount, count($orderedWinners));
            $remainder = $pot->amount % count($orderedWinners);
            $amounts = [];
            foreach ($orderedWinners as $index => $playerId) {
                $amount = $base + ($index < $remainder ? 1 : 0);
                $players[$playerId]->award($amount);
                $amounts[$playerId] = $amount;
                $winnerIds[$playerId] = true;
            }
            $rankData = [];
            foreach ($ranks as $playerId => $rank) {
                $rankData[$playerId] = [
                    'category' => $rank->category->name,
                    'kickers' => $rank->tieBreak,
                ];
            }
            $awards[] = new PotAward($pot, $amounts, $rankData);
        }

        $showdownOrder = $endReason === EndReason::Showdown
            ? $this->showdownOrder($players, $buttonSeat, $showdownFirstPlayerId)
            : [];
        $revealed = [];
        foreach ($showdownOrder as $playerId) {
            $player = $players[$playerId];
            $shouldReveal = !$player->folded && ($revealAllEligible || isset($winnerIds[$playerId]));
            $player->revealed = $shouldReveal;
            if ($shouldReveal) {
                $revealed[$playerId] = array_map(static fn (Card $card): string => $card->code(), $player->holeCards());
            }
        }

        $playerResults = [];
        $uncalledReturns = [];
        $finalTotal = 0;
        foreach ($players as $playerId => $player) {
            $playerResults[$playerId] = new PlayerSettlement(
                $playerId,
                $player->seatNumber,
                $player->openingStack,
                $player->grossCommitted,
                $player->uncalledReturned,
                $player->netCommitted(),
                $player->potAwarded,
                $player->stack,
                $player->netGameProfit(),
                $player->folded,
            );
            if ($player->uncalledReturned > 0) {
                $uncalledReturns[$playerId] = $player->uncalledReturned;
            }
            $finalTotal = ChipAmount::add($finalTotal, $player->stack);
        }
        if ($openingTotal !== $finalTotal) {
            throw new InvariantViolation("Chip conservation failed: opened {$openingTotal}, finished {$finalTotal}.");
        }

        return new SettlementResult(
            $handId,
            $endReason,
            array_map(static fn (Card $card): string => $card->code(), $board),
            $awards,
            $playerResults,
            $revealed,
            $uncalledReturns,
            $showdownOrder,
        );
    }

    /**
     * @param list<string> $eligibleIds
     * @param array<string, PlayerState> $players
     * @param list<Card> $board
     * @return array{list<string>, array<string, HandRank>}
     */
    private function winners(array $eligibleIds, array $players, array $board, EndReason $reason): array
    {
        if (count($eligibleIds) === 1) {
            return [[$eligibleIds[0]], []];
        }
        if ($reason !== EndReason::Showdown || count($board) !== 5) {
            throw new InvariantViolation('A contested pot requires a complete showdown board.');
        }

        $best = null;
        $winners = [];
        $winningRanks = [];
        foreach ($eligibleIds as $playerId) {
            $rank = $this->evaluator->evaluate([...$players[$playerId]->holeCards(), ...$board]);
            $comparison = $best === null ? 1 : $rank->compareTo($best);
            if ($comparison > 0) {
                $best = $rank;
                $winners = [$playerId];
                $winningRanks = [$playerId => $rank];
            } elseif ($comparison === 0) {
                $winners[] = $playerId;
                $winningRanks[$playerId] = $rank;
            }
        }

        return [$winners, $winningRanks];
    }

    /** @param list<string> $winnerIds @param array<string, PlayerState> $players @return list<string> */
    private function clockwiseWinners(array $winnerIds, array $players, int $buttonSeat): array
    {
        $idBySeat = [];
        foreach ($winnerIds as $playerId) {
            $idBySeat[$players[$playerId]->seatNumber] = $playerId;
        }
        $ordered = [];
        foreach (SeatOrder::clockwiseFrom($buttonSeat, array_keys($idBySeat)) as $seat) {
            $ordered[] = $idBySeat[$seat];
        }
        return $ordered;
    }

    /** @param array<string, PlayerState> $players @return list<string> */
    private function showdownOrder(array $players, int $buttonSeat, ?string $firstPlayerId): array
    {
        $idBySeat = [];
        foreach ($players as $player) {
            if (!$player->folded) {
                $idBySeat[$player->seatNumber] = $player->playerId;
            }
        }
        $cursor = $buttonSeat;
        if ($firstPlayerId !== null && isset($players[$firstPlayerId]) && !$players[$firstPlayerId]->folded) {
            $cursor = SeatOrder::nextBefore($players[$firstPlayerId]->seatNumber, array_keys($idBySeat));
        }
        $ordered = [];
        foreach (SeatOrder::clockwiseFrom($cursor, array_keys($idBySeat)) as $seat) {
            $ordered[] = $idBySeat[$seat];
        }
        return $ordered;
    }
}
