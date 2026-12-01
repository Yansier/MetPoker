<?php

declare(strict_types=1);

namespace MetPoker\Domain\Bot\Context;

use InvalidArgumentException;
use MetPoker\Domain\Bot\Profile\BotProfile;
use MetPoker\Domain\Poker\Betting\LegalActions;
use MetPoker\Domain\Poker\Card\Card;
use MetPoker\Domain\Poker\Chip\ChipAmount;
use MetPoker\Domain\Poker\Contracts\RandomSource;
use MetPoker\Domain\Poker\Game\HandPhase;
use MetPoker\Domain\Poker\Table\SeatOrder;

final readonly class BotDecisionContext
{
    private BotPublicPlayer $actor;

    /**
     * @param list<Card> $holeCards
     * @param list<Card> $board
     * @param list<BotPublicPlayer> $players
     */
    public function __construct(
        public string $handId,
        public string $turnId,
        public string $playerId,
        public array $holeCards,
        public array $board,
        public HandPhase $phase,
        public int $seatNumber,
        public int $buttonSeat,
        public int $smallBlind,
        public int $bigBlind,
        public array $players,
        public int $pot,
        public int $currentBet,
        public LegalActions $legal,
        public BotProfile $profile,
        public RandomSource $decisionRandom,
        public RandomSource $samplingRandom,
        public int $aggressiveActionsThisRound = 0,
    ) {
        $boardCount = match ($phase) {
            HandPhase::Preflop => 0,
            HandPhase::Flop => 3,
            HandPhase::Turn => 4,
            HandPhase::River => 5,
            default => throw new InvalidArgumentException('The hand is not waiting for a poker decision.'),
        };
        if ($handId === '' || $turnId === '' || $playerId === '' || $legal->types === []) {
            throw new InvalidArgumentException('A decision requires an identified live action turn.');
        }
        if ($decisionRandom === $samplingRandom) {
            throw new InvalidArgumentException('Action selection and equity sampling require separate random sources.');
        }
        if (!array_is_list($holeCards) || count($holeCards) !== 2 || !array_is_list($board) || count($board) !== $boardCount) {
            throw new InvalidArgumentException('Card counts do not match the betting street.');
        }
        $known = array_map(static fn (Card $card): string => $card->code(), [...$holeCards, ...$board]);
        if (count(array_unique($known)) !== count($known)) {
            throw new InvalidArgumentException('Known cards must be unique.');
        }
        if ($smallBlind <= 0 || $bigBlind < $smallBlind || $aggressiveActionsThisRound < 0) {
            throw new InvalidArgumentException('Invalid blind or public action summary.');
        }
        ChipAmount::assert($bigBlind, 'big blind');
        ChipAmount::assert($pot, 'pot');
        ChipAmount::assert($currentBet, 'current bet');
        $this->actor = self::actorFrom($players, $playerId, $seatNumber, $buttonSeat);
    }

    public function hero(): BotPublicPlayer
    {
        return $this->actor;
    }

    public function opponentCount(): int
    {
        $count = 0;
        foreach ($this->players as $player) {
            if ($player->playerId !== $this->playerId && !$player->folded) {
                ++$count;
            }
        }
        return $count;
    }

    /** Relative street position between 0 (early) and 1 (late). */
    public function position(): float
    {
        $seats = array_column($this->players, 'seatNumber');
        $after = $this->buttonSeat;
        if ($this->phase === HandPhase::Preflop) {
            $smallBlindSeat = count($seats) === 2 ? $this->buttonSeat : SeatOrder::next($this->buttonSeat, $seats);
            $after = SeatOrder::next($smallBlindSeat, $seats);
        }
        $actSeats = [];
        foreach ($this->players as $player) {
            if (!$player->folded && !$player->allIn && $player->stack > 0) {
                $actSeats[] = $player->seatNumber;
            }
        }
        if (count($actSeats) === 1) {
            return 0.5;
        }
        $ordered = SeatOrder::clockwiseFrom($after, $actSeats);
        $index = array_search($this->seatNumber, $ordered, true);
        return $index / (count($ordered) - 1);
    }

    /** How many further chips the deepest live opponent can match this street. */
    public function effectiveStack(): int
    {
        $opponentCapacity = 0;
        foreach ($this->players as $player) {
            if ($player->playerId !== $this->playerId && !$player->folded) {
                $opponentCapacity = max($opponentCapacity, $player->stack + $player->roundCommitted - $this->actor->roundCommitted);
            }
        }
        return min($this->actor->stack, $opponentCapacity);
    }

    /** Only includes opponent contributions up to the actor's total commitment after calling. */
    public function contestablePotAfterCall(): int
    {
        $cap = $this->actor->netCommitted + $this->legal->actualCallAmount;
        $matched = 0;
        $otherChips = 0;
        foreach ($this->players as $player) {
            if ($player->playerId !== $this->playerId) {
                $matched = max($matched, $player->netCommitted);
                $otherChips += min($player->netCommitted, $cap);
            }
        }
        return min($cap, $matched) + $otherChips;
    }

    public function potOdds(): float
    {
        $contestable = $this->contestablePotAfterCall();
        return $contestable > 0 ? min(1.0, $this->legal->actualCallAmount / $contestable) : 0.0;
    }

    /** @param list<BotPublicPlayer> $players */
    private static function actorFrom(array $players, string $id, int $seat, int $button): BotPublicPlayer
    {
        if (!array_is_list($players) || count($players) < 2 || count($players) > 9) {
            throw new InvalidArgumentException('A decision requires a valid hand roster.');
        }
        $ids = array_column($players, 'playerId');
        $seats = array_column($players, 'seatNumber');
        if (count(array_unique($ids)) !== count($players) || count(array_unique($seats)) !== count($players)
            || !in_array($button, $seats, true)) {
            throw new InvalidArgumentException('Duplicate or missing seats in the decision roster.');
        }
        foreach ($players as $player) {
            if ($player->playerId === $id && $player->seatNumber === $seat
                && !$player->folded && !$player->allIn && $player->stack > 0) {
                return $player;
            }
        }
        throw new InvalidArgumentException('The decision actor is not eligible to act.');
    }
}
