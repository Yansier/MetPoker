<?php

declare(strict_types=1);

namespace MetPoker\Tests\Unit;

use MetPoker\Domain\Poker\Betting\ActionType;
use MetPoker\Domain\Poker\Betting\PlayerAction;
use MetPoker\Domain\Poker\Exception\InvalidAction;
use MetPoker\Domain\Poker\Game\PokerHand;
use MetPoker\Domain\Poker\Table\Seat;
use MetPoker\Tests\Support\DeckFactory;
use MetPoker\Tests\Support\HandDriver;
use PHPUnit\Framework\TestCase;

final class PokerHandInvalidActionTest extends TestCase
{
    public function testInvalidIdentityAmountsAndTypesAreAtomic(): void
    {
        $hand = PokerHand::start(
            'invalids',
            [new Seat('A', 1, 1_000), new Seat('B', 2, 1_000)],
            1,
            50,
            100,
            DeckFactory::withTop([]),
        );
        $turn = $hand->turnId() ?? '';
        $actions = [
            new PlayerAction('invalids', $turn, 'B', ActionType::Call),
            new PlayerAction('wrong-hand', $turn, 'A', ActionType::Call),
            new PlayerAction('invalids', $turn, 'A', ActionType::Check),
            new PlayerAction('invalids', $turn, 'A', ActionType::Raise, -1),
            new PlayerAction('invalids', $turn, 'A', ActionType::Raise, 150),
            new PlayerAction('invalids', $turn, 'A', ActionType::Raise, 2_000),
            new PlayerAction('invalids', $turn, 'A', ActionType::AllIn, 999),
        ];
        foreach ($actions as $action) {
            $before = $this->snapshot($hand);
            try {
                $hand->act($action);
                self::fail('Invalid action was accepted.');
            } catch (InvalidAction) {
                self::assertSame($before, $this->snapshot($hand));
            }
        }

        $before = $this->snapshot($hand);
        try {
            /** @phpstan-ignore-next-line intentional scalar type violation */
            new PlayerAction('invalids', $turn, 'A', ActionType::Raise, 200.5);
            self::fail('Non-integer target was accepted.');
        } catch (\TypeError) {
            self::assertSame($before, $this->snapshot($hand));
        }
    }

    public function testSettledHandRejectsFurtherActionsWithoutMutation(): void
    {
        $hand = PokerHand::start(
            'settled-reject',
            [new Seat('A', 1, 1_000), new Seat('B', 2, 1_000)],
            1,
            50,
            100,
            DeckFactory::withTop([]),
        );
        HandDriver::act($hand, ActionType::Fold);
        $before = $this->snapshot($hand);
        try {
            $hand->act(new PlayerAction('settled-reject', 'old', 'A', ActionType::Check));
            self::fail('Settled hand accepted an action.');
        } catch (InvalidAction) {
            self::assertSame($before, $this->snapshot($hand));
        }
    }

    /** @return array<mixed> */
    private function snapshot(PokerHand $hand): array
    {
        return [
            $hand->phase(), $hand->turnId(), $hand->currentPlayerId(), $hand->remainingDeckCount(),
            count($hand->publicEvents()), $hand->playerState('A'), $hand->playerState('B'), $hand->settlement(),
        ];
    }
}
