<?php

declare(strict_types=1);

namespace MetPoker\Tests\Unit;

use MetPoker\Domain\Poker\Card\Card;
use MetPoker\Domain\Poker\Exception\InvariantViolation;
use MetPoker\Domain\Poker\Game\EndReason;
use MetPoker\Domain\Poker\Game\PlayerState;
use MetPoker\Domain\Poker\Settlement\SettlementService;
use PHPUnit\Framework\TestCase;

final class SettlementTest extends TestCase
{
    public function testSingleEligiblePlayerWinsMatchedSidePot(): void
    {
        $a = new PlayerState('A', 1, 20);
        $b = new PlayerState('B', 2, 20);
        $c = new PlayerState('C', 3, 5);
        $a->commit(10);
        $b->commit(10);
        $b->folded = true;
        $c->commit(5);
        $board = array_map(Card::fromString(...), ['AS', 'KS', 'QS', 'JS', 'TS']);
        $result = (new SettlementService())->settle('solo-side', ['A' => $a, 'B' => $b, 'C' => $c], $board, 3, EndReason::Showdown, false);
        $side = $result->potAwards[1];
        self::assertSame(['A', 'B'], $side->pot->layers[0]->contributors);
        self::assertSame(['A'], $side->pot->eligiblePlayerIds);
        self::assertSame(['A' => 10], $side->amountsByPlayer);
        self::assertSame(0, $b->potAwarded);
    }

    public function testRepeatedSettlementRejectsWholeRosterBeforeAnyMutation(): void
    {
        $a = new PlayerState('A', 1, 20);
        $b = new PlayerState('B', 2, 20);
        $a->commit(5);
        $b->commit(5);
        $b->folded = true;
        $players = ['A' => $a, 'B' => $b];
        $result = (new SettlementService())->settle('once', $players, [], 1, EndReason::Uncontested, false);
        self::assertSame(25, $result->players['A']->finalStack);
        $before = serialize($players);
        try {
            (new SettlementService())->settle('different-hand-id', $players, [], 1, EndReason::Uncontested, false);
            self::fail('Previously settled player states were accepted.');
        } catch (InvariantViolation) {
            self::assertSame($before, serialize($players));
        }
    }

    public function testFailedSettlementLeavesStateIntactForCorrectedRetry(): void
    {
        $a = new PlayerState('A', 1, 20);
        $b = new PlayerState('B', 2, 20);
        $a->commit(5);
        $b->commit(5);
        $b->folded = true;
        --$b->stack;
        $players = ['A' => $a, 'B' => $b];
        $service = new SettlementService();
        $before = serialize($players);
        try {
            $service->settle('retry', $players, [], 1, EndReason::Uncontested, false);
            self::fail('An inconsistent ledger was accepted.');
        } catch (InvariantViolation) {
            self::assertSame($before, serialize($players));
        }
        ++$b->stack;
        $result = $service->settle('retry', $players, [], 1, EndReason::Uncontested, false);
        self::assertSame(25, $result->players['A']->finalStack);
        self::assertSame(15, $result->players['B']->finalStack);
    }

    public function testZeroAwardRosterStillCannotBeReused(): void
    {
        $a = new PlayerState('A', 1, 20);
        $b = new PlayerState('B', 2, 20);
        $b->folded = true;
        $players = ['A' => $a, 'B' => $b];
        $service = new SettlementService();
        $result = $service->settle('empty', $players, [], 1, EndReason::Uncontested, false);
        self::assertSame([], $result->potAwards);
        $this->expectException(InvariantViolation::class);
        $service->settle('empty', $players, [], 1, EndReason::Uncontested, false);
    }

    public function testTieSplitsPotAndOddChipStartsLeftOfButtonSkippingNonWinners(): void
    {
        $players = [
            'A' => new PlayerState('A', 1, 10),
            'B' => new PlayerState('B', 4, 10),
            'C' => new PlayerState('C', 7, 10),
        ];
        $players['A']->receive(Card::fromString('2C'));
        $players['A']->receive(Card::fromString('3D'));
        $players['B']->receive(Card::fromString('4C'));
        $players['B']->receive(Card::fromString('5D'));
        $players['C']->receive(Card::fromString('6C'));
        $players['C']->receive(Card::fromString('7D'));
        foreach ($players as $player) {
            $player->commit(1);
        }
        $players['C']->folded = true;
        $board = array_map(Card::fromString(...), ['AS', 'KS', 'QS', 'JS', 'TS']);

        $result = (new SettlementService())->settle('odd', $players, $board, 7, EndReason::Showdown, false);
        self::assertSame(['A' => 2, 'B' => 1], $result->potAwards[0]->amountsByPlayer);
        self::assertSame(11, $result->players['A']->finalStack);
        self::assertSame(10, $result->players['B']->finalStack);
        self::assertSame(9, $result->players['C']->finalStack);
        self::assertSame(['A', 'B'], array_keys($result->revealedHoleCards));
    }

    public function testMergedArtificialLayersSplitSixteenEightEight(): void
    {
        $spec = [
            'A' => [1, 5, ['2C', '3D'], false],
            'B' => [2, 5, ['4C', '5D'], false],
            'C' => [3, 1, ['6C', '7D'], true],
            'D' => [4, 2, ['8C', '9D'], true],
            'E' => [5, 3, ['TC', 'JD'], true],
        ];
        $players = [];
        foreach ($spec as $playerId => [$seat, $commitment, $cards, $folded]) {
            $player = new PlayerState($playerId, $seat, 10);
            $player->receive(Card::fromString($cards[0]));
            $player->receive(Card::fromString($cards[1]));
            $player->commit($commitment);
            $player->folded = $folded;
            $players[$playerId] = $player;
        }
        $board = array_map(Card::fromString(...), ['AS', 'KS', 'QS', 'JS', 'TS']);
        $result = (new SettlementService())->settle('merged', $players, $board, 5, EndReason::Showdown, false);
        self::assertCount(1, $result->potAwards);
        self::assertSame(16, $result->potAwards[0]->pot->amount);
        self::assertSame(['A' => 8, 'B' => 8], $result->potAwards[0]->amountsByPlayer);
        self::assertCount(4, $result->potAwards[0]->pot->layers);
    }
}
