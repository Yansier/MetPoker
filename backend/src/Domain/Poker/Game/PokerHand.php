<?php

declare(strict_types=1);

namespace MetPoker\Domain\Poker\Game;

use MetPoker\Domain\Poker\Betting\ActionType;
use MetPoker\Domain\Poker\Betting\AllInCategory;
use MetPoker\Domain\Poker\Betting\LegalActions;
use MetPoker\Domain\Poker\Betting\PlayerAction;
use MetPoker\Domain\Poker\Card\Card;
use MetPoker\Domain\Poker\Card\Deck;
use MetPoker\Domain\Poker\Chip\ChipAmount;
use MetPoker\Domain\Poker\Event\DomainEvent;
use MetPoker\Domain\Poker\Exception\InvalidAction;
use MetPoker\Domain\Poker\Exception\InvariantViolation;
use MetPoker\Domain\Poker\Settlement\SettlementResult;
use MetPoker\Domain\Poker\Settlement\SettlementService;
use MetPoker\Domain\Poker\Table\Seat;
use MetPoker\Domain\Poker\Table\SeatOrder;

final class PokerHand
{
    /** @var array<int|string, PlayerState> PHP can coerce numeric map keys; PlayerState holds the string ID. */
    private array $players = [];
    /** @var array<int, string> */
    private array $playerIdBySeat = [];
    /** @var list<Card> */
    private array $board = [];
    /** @var list<Card> */
    private array $burned = [];
    /** @var list<DomainEvent> */
    private array $events = [];
    private HandPhase $phase = HandPhase::PostingBlinds;
    private int $currentBet = 0;
    private int $lastFullRaiseSize;
    private ?string $currentPlayerId = null;
    private ?string $turnId = null;
    private int $turnSequence = 0;
    private ?SettlementResult $settlementResult = null;
    private bool $allInCardsPublished = false;
    private ?string $lastAggressorThisRound = null;

    /** @param list<Seat> $seats */
    private function __construct(
        private readonly string $handId,
        array $seats,
        private readonly int $buttonSeat,
        private readonly int $smallBlind,
        private readonly int $bigBlind,
        private Deck $deck,
        private readonly SettlementService $settlementService,
    ) {
        $this->validateSetup($seats);
        $this->lastFullRaiseSize = $bigBlind;
        foreach ($seats as $seat) {
            $this->players[$seat->playerId] = new PlayerState($seat->playerId, $seat->seatNumber, $seat->stack);
            $this->playerIdBySeat[$seat->seatNumber] = $seat->playerId;
        }
        ksort($this->playerIdBySeat, SORT_NUMERIC);
    }

    public function __clone(): void
    {
        $this->deck = clone $this->deck;
        foreach ($this->players as $id => $state) {
            $this->players[$id] = clone $state;
        }
    }

    /** @param list<Seat> $seats */
    public static function start(
        string $handId,
        array $seats,
        int $buttonSeat,
        int $smallBlind,
        int $bigBlind,
        Deck $deck,
        ?SettlementService $settlementService = null,
    ): self {
        if ($deck->remaining() !== 52) {
            throw new \InvalidArgumentException('A new hand requires an unconsumed 52-card deck.');
        }
        $hand = new self(
            $handId,
            $seats,
            $buttonSeat,
            $smallBlind,
            $bigBlind,
            clone $deck,
            $settlementService ?? new SettlementService(),
        );
        $hand->begin();
        return $hand;
    }

    public function act(PlayerAction $action): void
    {
        if ($this->phase === HandPhase::Settled) {
            throw new InvalidAction('The hand is already settled.');
        }
        if ($action->handId !== $this->handId) {
            throw new InvalidAction('The action belongs to another hand.');
        }
        if ($action->turnId !== $this->turnId) {
            throw new InvalidAction('The action turn is stale or invalid.');
        }
        if ($action->playerId !== $this->currentPlayerId) {
            throw new InvalidAction('It is not this player\'s turn.');
        }

        $player = $this->players[$action->playerId];
        $legal = $this->legalActions();
        if (!$legal->allows($action->type)) {
            throw new InvalidAction("Action {$action->type->value} is not legal now.");
        }

        $committed = 0;
        $allInCategory = null;
        $previousBet = $this->currentBet;
        $previousFullRaise = $this->lastFullRaiseSize;

        switch ($action->type) {
            case ActionType::Fold:
                $this->requireNoTarget($action);
                $player->folded = true;
                break;

            case ActionType::Check:
                $this->requireNoTarget($action);
                if ($legal->actualCallAmount !== 0) {
                    throw new InvalidAction('Cannot check while facing a call.');
                }
                break;

            case ActionType::Call:
                $this->requireNoTarget($action);
                $committed = $legal->actualCallAmount;
                $player->commit($committed);
                break;

            case ActionType::Bet:
                $target = $this->requireTarget($action);
                if ($legal->minimumBetTarget === null || $target < $legal->minimumBetTarget || $target >= $legal->maximumTarget) {
                    throw new InvalidAction('Bet target is outside the legal non-all-in range.');
                }
                $committed = $target - $player->roundCommitted;
                $player->commit($committed);
                $this->currentBet = $target;
                $this->lastFullRaiseSize = $target;
                break;

            case ActionType::Raise:
                $target = $this->requireTarget($action);
                if ($legal->minimumRaiseTarget === null || $target < $legal->minimumRaiseTarget || $target >= $legal->maximumTarget) {
                    throw new InvalidAction('Raise target is outside the legal non-all-in range.');
                }
                $committed = $target - $player->roundCommitted;
                $player->commit($committed);
                $this->currentBet = $target;
                $this->lastFullRaiseSize = $target - $previousBet;
                break;

            case ActionType::AllIn:
                if ($action->targetRoundTotal !== null && $action->targetRoundTotal !== $legal->maximumTarget) {
                    throw new InvalidAction('All-in target must equal the player\'s maximum target.');
                }
                $target = $legal->maximumTarget;
                $committed = $player->stack;
                $player->commit($committed);
                $allInCategory = $legal->allInCategory;
                if ($target > $this->currentBet) {
                    $increase = $target - $this->currentBet;
                    $this->currentBet = $target;
                    $isFullOpening = $previousBet === 0 && $target >= $this->bigBlind;
                    $isFullRaise = $previousBet > 0 && $increase >= $previousFullRaise;
                    if ($isFullOpening) {
                        $this->lastFullRaiseSize = $target;
                    } elseif ($isFullRaise) {
                        $this->lastFullRaiseSize = $increase;
                    }
                }
                break;
        }

        $player->acted = true;
        $player->lastFacedBet = $this->currentBet;
        $player->lastActionFullRaiseSize = $this->lastFullRaiseSize;
        if (in_array($action->type, [ActionType::Bet, ActionType::Raise], true)
            || ($action->type === ActionType::AllIn && $this->currentBet > $previousBet)) {
            $this->lastAggressorThisRound = $player->playerId;
        }
        $this->events[] = new DomainEvent('player_acted', [
            'player_id' => $player->playerId,
            'action' => $action->type->value,
            'committed' => $committed,
            'round_total' => $player->roundCommitted,
            'all_in_category' => $allInCategory?->value,
        ]);

        $this->currentPlayerId = null;
        $this->turnId = null;
        $this->continueAfterAction($player->seatNumber);
    }

    public function legalActions(): LegalActions
    {
        if ($this->currentPlayerId === null || $this->phase === HandPhase::Settled) {
            throw new InvalidAction('There is no player awaiting an action.');
        }
        $player = $this->players[$this->currentPlayerId];
        $effectiveBet = $this->effectiveBetFor($player);
        $callAmount = max(0, $this->currentBet - $player->roundCommitted);
        $actualCall = min($player->stack, max(0, $effectiveBet - $player->roundCommitted));
        $maximum = ChipAmount::add($player->roundCommitted, $player->stack);
        $hasResponder = $this->hasRespondingOpponent($player->playerId);
        $raiseReopened = !$player->acted
            || ($this->currentBet - $player->lastFacedBet) >= $player->lastActionFullRaiseSize;

        $types = [];
        if ($actualCall > 0) {
            $types[] = ActionType::Fold;
            $types[] = ActionType::Call;
        } else {
            $types[] = ActionType::Check;
        }

        $minimumBet = null;
        $minimumRaise = null;
        if ($this->currentBet === 0 && $hasResponder && $maximum >= $this->bigBlind && $maximum > $this->bigBlind) {
            $types[] = ActionType::Bet;
            $minimumBet = $this->bigBlind;
        }
        if ($this->currentBet > 0 && $hasResponder && $raiseReopened) {
            $candidate = $this->currentBet <= ChipAmount::MAXIMUM - $this->lastFullRaiseSize
                ? $this->currentBet + $this->lastFullRaiseSize
                : null;
            if ($candidate !== null && $maximum > $candidate) {
                $types[] = ActionType::Raise;
                $minimumRaise = $candidate;
            }
        }

        $allInCategory = $this->allInCategory($player, $effectiveBet, $hasResponder, $raiseReopened);
        if ($allInCategory !== null && $player->stack > 0) {
            $types[] = ActionType::AllIn;
        }

        return new LegalActions(
            array_values(array_unique($types, SORT_REGULAR)),
            $callAmount,
            $actualCall,
            $minimumBet,
            $minimumRaise,
            $maximum,
            $raiseReopened,
            $hasResponder,
            $allInCategory,
        );
    }

    public function handId(): string { return $this->handId; }
    public function phase(): HandPhase { return $this->phase; }
    public function currentPlayerId(): ?string { return $this->currentPlayerId; }
    public function turnId(): ?string { return $this->turnId; }
    public function buttonSeat(): int { return $this->buttonSeat; }
    public function currentBet(): int { return $this->currentBet; }
    public function lastFullRaiseSize(): int { return $this->lastFullRaiseSize; }
    public function remainingDeckCount(): int { return $this->deck->remaining(); }
    public function burnedCardCount(): int { return count($this->burned); }
    /** @return array<int, string> Occupied seat number to player ID. */
    public function publicSeats(): array { return $this->playerIdBySeat; }
    /** @return array{small: int, big: int} */
    public function blinds(): array { return ['small' => $this->smallBlind, 'big' => $this->bigBlind]; }
    /** @return list<string> */
    public function boardCodes(): array { return array_map(static fn (Card $card): string => $card->code(), $this->board); }
    public function settlement(): ?SettlementResult { return $this->settlementResult; }

    /** @return array{stack:int,round_committed:int,gross_committed:int,uncalled_returned:int,net_committed:int,pot_awarded:int,folded:bool,all_in:bool,acted:bool} */
    public function playerState(string $playerId): array
    {
        $player = $this->players[$playerId] ?? throw new \InvalidArgumentException('Unknown player.');
        return [
            'stack' => $player->stack,
            'round_committed' => $player->roundCommitted,
            'gross_committed' => $player->grossCommitted,
            'uncalled_returned' => $player->uncalledReturned,
            'net_committed' => $player->netCommitted(),
            'pot_awarded' => $player->potAwarded,
            'folded' => $player->folded,
            'all_in' => $player->allIn,
            'acted' => $player->acted,
        ];
    }

    /** @return list<DomainEvent> */
    public function publicEvents(int $offset = 0): array
    {
        return array_values(array_filter(array_slice($this->events, $offset),
            static fn (DomainEvent $event): bool => $event->privateForPlayerId === null));
    }

    public function eventCount(): int { return count($this->events); }

    /** @return list<DomainEvent> */
    public function eventsVisibleTo(string $playerId): array
    {
        return array_values(array_filter(
            $this->events,
            static fn (DomainEvent $event): bool => $event->privateForPlayerId === null || $event->privateForPlayerId === $playerId,
        ));
    }

    /** @param list<Seat> $seats */
    private function validateSetup(array $seats): void
    {
        if ($this->handId === '') {
            throw new \InvalidArgumentException('Hand ID cannot be empty.');
        }
        if (count($seats) < 2 || count($seats) > 9) {
            throw new \InvalidArgumentException('A hand requires between two and nine seats.');
        }
        ChipAmount::assert($this->smallBlind, 'small blind');
        ChipAmount::assert($this->bigBlind, 'big blind');
        if ($this->smallBlind <= 0 || $this->bigBlind < $this->smallBlind) {
            throw new \InvalidArgumentException('Blinds must be positive and the big blind cannot be smaller.');
        }
        $ids = array_map(static fn (Seat $seat): string => $seat->playerId, $seats);
        $seatNumbers = array_map(static fn (Seat $seat): int => $seat->seatNumber, $seats);
        if (count(array_unique($ids)) !== count($ids) || count(array_unique($seatNumbers)) !== count($seatNumbers)) {
            throw new \InvalidArgumentException('Player IDs and seat numbers must be unique.');
        }
        if (!in_array($this->buttonSeat, $seatNumbers, true)) {
            throw new \InvalidArgumentException('The button must be on an occupied seat.');
        }
        $total = 0;
        foreach ($seats as $seat) {
            $total = ChipAmount::add($total, $seat->stack);
        }
    }

    private function begin(): void
    {
        $seats = array_keys($this->playerIdBySeat);
        $headsUp = count($seats) === 2;
        $smallBlindSeat = $headsUp ? $this->buttonSeat : SeatOrder::next($this->buttonSeat, $seats);
        $bigBlindSeat = SeatOrder::next($smallBlindSeat, $seats);
        $this->postBlind($smallBlindSeat, $this->smallBlind, 'small_blind');
        $this->postBlind($bigBlindSeat, $this->bigBlind, 'big_blind');
        $this->currentBet = $this->bigBlind;

        $dealOrder = SeatOrder::clockwiseFrom($this->buttonSeat, $seats);
        for ($round = 0; $round < 2; ++$round) {
            foreach ($dealOrder as $seat) {
                $player = $this->players[$this->playerIdBySeat[$seat]];
                $card = $this->deck->draw();
                $player->receive($card);
                $this->events[] = new DomainEvent(
                    'hole_card_dealt',
                    ['card' => $card->code(), 'card_index' => $round],
                    $player->playerId,
                );
            }
        }

        $this->phase = HandPhase::Preflop;
        $firstSeat = $headsUp ? $this->buttonSeat : SeatOrder::next($bigBlindSeat, $seats);
        $this->events[] = new DomainEvent('betting_round_started', ['phase' => $this->phase->value]);
        if ($this->noFurtherBettingPossible()) {
            $this->finishRound();
            return;
        }
        $this->selectNextActor(SeatOrder::nextBefore($firstSeat, $seats));
    }

    private function postBlind(int $seat, int $nominal, string $type): void
    {
        $player = $this->players[$this->playerIdBySeat[$seat]];
        $amount = min($nominal, $player->stack);
        $player->commit($amount);
        $this->events[] = new DomainEvent('blind_posted', [
            'player_id' => $player->playerId,
            'blind' => $type,
            'amount' => $amount,
        ]);
    }

    private function continueAfterAction(int $afterSeat): void
    {
        if (count($this->livePlayers()) === 1) {
            $this->resolveUncalledRoundExcess();
            $this->settle(EndReason::Uncontested, false);
            return;
        }
        if ($this->noFurtherBettingPossible() || $this->roundComplete()) {
            $this->finishRound();
            return;
        }
        $this->selectNextActor($afterSeat);
    }

    private function finishRound(): void
    {
        $this->resolveUncalledRoundExcess();
        if ($this->phase === HandPhase::River) {
            if ($this->hasEligibleAllIn()) {
                $this->publishAllInCards();
            }
            $this->phase = HandPhase::Showdown;
            $this->settle(EndReason::Showdown, $this->allInCardsPublished);
            return;
        }

        if (count($this->playersAbleToBet()) < 2) {
            $this->publishAllInCards();
            while ($this->phase !== HandPhase::River) {
                $this->dealNextStreet();
            }
            $this->phase = HandPhase::Showdown;
            $this->settle(EndReason::Showdown, true);
            return;
        }

        $this->dealNextStreet();
        $this->resetBettingRound();
        $this->events[] = new DomainEvent('betting_round_started', ['phase' => $this->phase->value]);
        $this->selectNextActor($this->buttonSeat);
    }

    private function dealNextStreet(): void
    {
        $this->burned[] = $this->deck->burn();
        $count = match ($this->phase) {
            HandPhase::Preflop => 3,
            HandPhase::Flop, HandPhase::Turn => 1,
            default => throw new InvariantViolation('Cannot deal another street from the current phase.'),
        };
        $this->phase = match ($this->phase) {
            HandPhase::Preflop => HandPhase::Flop,
            HandPhase::Flop => HandPhase::Turn,
            HandPhase::Turn => HandPhase::River,
            default => throw new InvariantViolation('Invalid street transition.'),
        };
        $dealt = [];
        for ($index = 0; $index < $count; ++$index) {
            $card = $this->deck->draw();
            $this->board[] = $card;
            $dealt[] = $card->code();
        }
        $this->events[] = new DomainEvent('board_dealt', ['phase' => $this->phase->value, 'cards' => $dealt]);
    }

    private function resetBettingRound(): void
    {
        $this->currentBet = 0;
        $this->lastFullRaiseSize = $this->bigBlind;
        $this->lastAggressorThisRound = null;
        foreach ($this->players as $player) {
            $player->roundCommitted = 0;
            $player->acted = false;
            $player->lastFacedBet = 0;
            $player->lastActionFullRaiseSize = $this->bigBlind;
        }
    }

    private function selectNextActor(int $afterSeat): void
    {
        $candidates = [];
        foreach ($this->players as $player) {
            if (!$player->folded && $player->stack > 0 && (!$player->acted || $this->effectiveBetFor($player) > $player->roundCommitted)) {
                $candidates[$player->seatNumber] = $player->playerId;
            }
        }
        foreach (SeatOrder::clockwiseFrom($afterSeat, array_keys($candidates)) as $seat) {
            $this->currentPlayerId = $candidates[$seat];
            $this->turnId = $this->handId . ':' . (++$this->turnSequence);
            $this->events[] = new DomainEvent('turn_started', [
                'turn_id' => $this->turnId,
                'player_id' => $this->currentPlayerId,
            ]);
            return;
        }
        throw new InvariantViolation('No legal actor was found for an incomplete betting round.');
    }

    private function roundComplete(): bool
    {
        foreach ($this->playersAbleToBet() as $player) {
            if (!$player->acted || $this->effectiveBetFor($player) > $player->roundCommitted) {
                return false;
            }
        }
        return true;
    }

    private function effectiveBetFor(PlayerState $player): int
    {
        $able = $this->playersAbleToBet();
        if (count($able) !== 1 || $able[0]->playerId !== $player->playerId) {
            return $this->currentBet;
        }
        $opponentMaximum = 0;
        foreach ($this->players as $opponent) {
            if ($opponent->playerId !== $player->playerId && !$opponent->folded) {
                $opponentMaximum = max($opponentMaximum, $opponent->roundCommitted);
            }
        }
        return min($this->currentBet, $opponentMaximum);
    }

    private function hasRespondingOpponent(string $playerId): bool
    {
        foreach ($this->players as $opponent) {
            if ($opponent->playerId !== $playerId && !$opponent->folded && $opponent->stack > 0) {
                return true;
            }
        }
        return false;
    }

    private function noFurtherBettingPossible(): bool
    {
        $able = $this->playersAbleToBet();
        if ($able === []) {
            return true;
        }
        return count($able) === 1 && $this->effectiveBetFor($able[0]) <= $able[0]->roundCommitted;
    }

    private function allInCategory(PlayerState $player, int $effectiveBet, bool $hasResponder, bool $raiseReopened): ?AllInCategory
    {
        $target = ChipAmount::add($player->roundCommitted, $player->stack);
        if ($target <= $effectiveBet) {
            return $target < $effectiveBet ? AllInCategory::ShortCall : AllInCategory::FullCall;
        }
        if (!$hasResponder || !$raiseReopened) {
            return null;
        }
        if ($this->currentBet === 0) {
            return $target < $this->bigBlind ? AllInCategory::ShortOpeningBet : AllInCategory::FullOpeningBet;
        }
        return ($target - $this->currentBet) < $this->lastFullRaiseSize
            ? AllInCategory::ShortRaise
            : AllInCategory::FullRaise;
    }

    private function resolveUncalledRoundExcess(): void
    {
        $commitments = [];
        foreach ($this->players as $player) {
            $commitments[$player->playerId] = $player->roundCommitted;
        }
        arsort($commitments, SORT_NUMERIC);
        if (count($commitments) < 2) {
            return;
        }
        $ids = array_keys($commitments);
        $highest = $commitments[$ids[0]];
        $second = $commitments[$ids[1]];
        if ($highest <= $second) {
            return;
        }
        $amount = $highest - $second;
        $player = $this->players[$ids[0]];
        $player->returnUncalled($amount);
        $this->events[] = new DomainEvent('uncalled_returned', ['player_id' => $player->playerId, 'amount' => $amount]);
    }

    private function publishAllInCards(): void
    {
        if ($this->allInCardsPublished) {
            return;
        }
        $cards = [];
        foreach ($this->players as $player) {
            if (!$player->folded) {
                $cards[$player->playerId] = array_map(static fn (Card $card): string => $card->code(), $player->holeCards());
            }
        }
        $this->events[] = new DomainEvent('all_in_cards_revealed', ['players' => $cards]);
        $this->allInCardsPublished = true;
    }

    private function hasEligibleAllIn(): bool
    {
        foreach ($this->players as $player) {
            if (!$player->folded && $player->allIn) {
                return true;
            }
        }
        return false;
    }

    private function settle(EndReason $reason, bool $revealAll): void
    {
        if ($this->settlementResult !== null) {
            return;
        }
        $this->settlementResult = $this->settlementService->settle(
            $this->handId,
            $this->players,
            $this->board,
            $this->buttonSeat,
            $reason,
            $revealAll,
            $reason === EndReason::Showdown ? $this->lastAggressorThisRound : null,
        );
        $this->phase = HandPhase::Settled;
        $this->events[] = new DomainEvent('hand_settled', [
            'reason' => $reason->value,
            'board' => $this->settlementResult->board,
            'revealed_hole_cards' => $this->settlementResult->revealedHoleCards,
        ]);
        $this->assertAccounting();
    }

    private function assertAccounting(): void
    {
        foreach ($this->players as $player) {
            if ($player->grossCommitted - $player->uncalledReturned !== $player->netCommitted()) {
                throw new InvariantViolation('Contribution accounting identity failed.');
            }
            if ($player->openingStack - $player->netCommitted() + $player->potAwarded !== $player->stack) {
                throw new InvariantViolation('Player stack accounting identity failed.');
            }
        }
    }

    /** @return list<PlayerState> */
    private function livePlayers(): array
    {
        return array_values(array_filter($this->players, static fn (PlayerState $player): bool => !$player->folded));
    }

    /** @return list<PlayerState> */
    private function playersAbleToBet(): array
    {
        return array_values(array_filter(
            $this->players,
            static fn (PlayerState $player): bool => !$player->folded && $player->stack > 0,
        ));
    }

    private function requireNoTarget(PlayerAction $action): void
    {
        if ($action->targetRoundTotal !== null) {
            throw new InvalidAction('This action does not accept a target.');
        }
    }

    private function requireTarget(PlayerAction $action): int
    {
        if ($action->targetRoundTotal === null) {
            throw new InvalidAction('This action requires a target round total.');
        }
        if ($action->targetRoundTotal < 0 || $action->targetRoundTotal > ChipAmount::MAXIMUM) {
            throw new InvalidAction('Target is outside the supported chip range.');
        }
        return $action->targetRoundTotal;
    }
}
