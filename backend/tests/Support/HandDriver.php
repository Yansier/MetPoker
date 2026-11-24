<?php

declare(strict_types=1);

namespace MetPoker\Tests\Support;

use MetPoker\Domain\Poker\Betting\ActionType;
use MetPoker\Domain\Poker\Betting\PlayerAction;
use MetPoker\Domain\Poker\Game\PokerHand;

final class HandDriver
{
    public static function act(PokerHand $hand, ActionType $type, ?int $target = null): void
    {
        $hand->act(new PlayerAction(
            $hand->handId(),
            $hand->turnId() ?? throw new \LogicException('No current turn.'),
            $hand->currentPlayerId() ?? throw new \LogicException('No current player.'),
            $type,
            $target,
        ));
    }
}
