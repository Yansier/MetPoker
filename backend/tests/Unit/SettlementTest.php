<?php

declare(strict_types=1);

namespace MetPoker\Tests\Unit;

use MetPoker\Domain\Poker\Card\Card;
use MetPoker\Domain\Poker\Game\EndReason;
use MetPoker\Domain\Poker\Game\PlayerState;
use MetPoker\Domain\Poker\Settlement\SettlementService;
use PHPUnit\Framework\TestCase;

final class SettlementTest extends TestCase
{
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
