<?php

declare(strict_types=1);

namespace MetPoker\Application\Bot;

use MetPoker\Domain\Bot\Context\BotDecisionContext;
use MetPoker\Domain\Bot\Context\BotPublicPlayer;
use MetPoker\Domain\Bot\Profile\BotProfile;
use MetPoker\Domain\Poker\Betting\ActionType;
use MetPoker\Domain\Poker\Betting\AllInCategory;
use MetPoker\Domain\Poker\Card\Card;
use MetPoker\Domain\Poker\Chip\ChipAmount;
use MetPoker\Domain\Poker\Contracts\RandomSource;
use MetPoker\Domain\Poker\Exception\InvariantViolation;
use MetPoker\Domain\Poker\Game\PokerHand;

final class BotDecisionContextFactory
{
    public function create(
        PokerHand $hand,
        string $playerId,
        BotProfile $profile,
        RandomSource $decisionRandom,
        RandomSource $samplingRandom,
    ): BotDecisionContext {
        $turn = $hand->turnId();
        if ($turn === null || $hand->currentPlayerId() !== $playerId) {
            throw new \InvalidArgumentException('A decision can only be scheduled for the current acting player.');
        }

        $holeCards = [];
        foreach ($hand->eventsVisibleTo($playerId) as $event) {
            if ($event->type === 'hole_card_dealt' && $event->privateForPlayerId === $playerId) {
                $holeCards[$event->payload['card_index']] = Card::fromString($event->payload['card']);
            }
        }
        if (array_keys($holeCards) !== [0, 1]) {
            throw new InvariantViolation('An acting player must have exactly two ordered private deal events.');
        }

        $players = [];
        $actorSeat = null;
        $pot = 0;
        foreach ($hand->publicSeats() as $seat => $id) {
            $state = $hand->playerState($id);
            $pot = ChipAmount::add($pot, $state['net_committed']);
            $players[] = new BotPublicPlayer(
                $id, $seat, $state['stack'], $state['round_committed'], $state['net_committed'], $state['folded'], $state['all_in'],
            );
            if ($id === $playerId) {
                $actorSeat = $seat;
            }
        }
        if ($actorSeat === null) {
            throw new InvariantViolation('The acting player is absent from the occupied seats.');
        }
        $blinds = $hand->blinds();

        return new BotDecisionContext(
            $hand->handId(), $turn, $playerId, $holeCards, array_map(Card::fromString(...), $hand->boardCodes()),
            $hand->phase(), $actorSeat, $hand->buttonSeat(), $blinds['small'], $blinds['big'], $players, $pot,
            $hand->currentBet(), $hand->legalActions(), $profile, $decisionRandom, $samplingRandom, $this->aggression($hand),
        );
    }

    private function aggression(PokerHand $hand): int
    {
        $count = 0;
        foreach (array_reverse($hand->publicEvents()) as $event) {
            if ($event->type === 'betting_round_started') {
                break;
            }
            if ($event->type !== 'player_acted') {
                continue;
            }
            $action = $event->payload['action'];
            $category = $event->payload['all_in_category'];
            if ($action === ActionType::Bet->value || $action === ActionType::Raise->value
                || ($action === ActionType::AllIn->value && $category !== AllInCategory::ShortCall->value
                    && $category !== AllInCategory::FullCall->value)) {
                ++$count;
            }
        }
        return $count;
    }
}
