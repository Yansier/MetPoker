<?php

declare(strict_types=1);

namespace MetPoker\Tests\Support;

use MetPoker\Domain\Poker\Betting\ActionType;
use MetPoker\Domain\Poker\Betting\PlayerAction;
use MetPoker\Domain\Poker\Exception\InvalidAction;
use MetPoker\Domain\Poker\Game\EndReason;
use MetPoker\Domain\Poker\Game\HandPhase;
use MetPoker\Domain\Poker\Game\PokerHand;
use MetPoker\Domain\Poker\Table\Seat;
use PHPUnit\Framework\Assert;

final class SimulationAudit
{
    private array $stats = [
        'hands' => 0, 'short_small_blind' => 0, 'short_big_blind' => 0,
        'all_ins' => 0, 'all_in_calls' => 0, 'side_pot_hands' => 0, 'multi_side_pot_hands' => 0, 'tie_hands' => 0,
        'odd_chip_pots' => 0, 'auto_runouts' => 0, 'uncontested_hands' => 0,
        'illegal_injected' => 0, 'illegal_rejected' => 0, 'illegal_accepted' => 0,
        'chip_drift' => 0, 'duplicate_cards' => 0, 'repeat_awards' => 0, 'non_terminating' => 0,
    ];
    private array $injections = [];
    private readonly SeededRandomSource $faultRandom;

    public function __construct(int $seed)
    {
        $this->faultRandom = new SeededRandomSource($seed ^ 0x51A7);
    }

    /**
     * Derives obligations from public action history and actual contributions,
     * then sometimes tries a command independently known to be invalid.
     *
     * @param list<Seat> $seats
     */
    public function verifyTurn(PokerHand $hand, array $seats, int $bigBlind, array &$commands): void
    {
        $actor = $hand->currentPlayerId();
        $turn = $hand->turnId();
        Assert::assertNotNull($actor);
        Assert::assertNotNull($turn);
        $actorState = $hand->playerState($actor);
        Assert::assertFalse($actorState['folded']);
        Assert::assertGreaterThan(0, $actorState['stack']);
        $opponents = [];
        foreach ($seats as $seat) {
            if ($seat->playerId === $actor) {
                continue;
            }
            $state = $hand->playerState($seat->playerId);
            if (!$state['folded']) {
                $opponents[] = $state;
            }
        }
        Assert::assertNotEmpty($opponents);
        $canRespond = count(array_filter($opponents, static fn (array $state): bool => $state['stack'] > 0)) > 0;
        [$high, $raiseSize, $lastAction] = $this->roundTerms($hand, $bigBlind);
        $effective = $canRespond ? $high : min($high, max(array_column($opponents, 'round_committed')));
        $roundPaid = $actorState['round_committed'];
        $owed = max(0, $effective - $roundPaid);
        $maximum = $roundPaid + $actorState['stack'];
        $canRaise = !isset($lastAction[$actor]) || $high - $lastAction[$actor][0] >= $lastAction[$actor][1];

        Assert::assertTrue($canRespond || $owed > 0, 'Unexpected turn with no responder and no matched amount owed.');
        $legal = $hand->legalActions();
        Assert::assertSame(max(0, $high - $roundPaid), $legal->callAmount);
        Assert::assertSame(min($actorState['stack'], $owed), $legal->actualCallAmount);
        Assert::assertSame($maximum, $legal->maximumTarget);
        Assert::assertSame($canRespond, $legal->hasRespondingOpponent);
        Assert::assertSame($canRaise, $legal->raiseReopened);

        $expected = $owed > 0 ? [ActionType::Fold, ActionType::Call] : [ActionType::Check];
        $minBet = null;
        $minRaise = null;
        if ($canRespond && $high === 0 && $maximum > $bigBlind) {
            $expected[] = ActionType::Bet;
            $minBet = $bigBlind;
        }
        if ($canRespond && $canRaise && $high > 0 && $maximum > $high + $raiseSize) {
            $expected[] = ActionType::Raise;
            $minRaise = $high + $raiseSize;
        }
        if ($maximum <= $effective || ($canRespond && $canRaise && $maximum > $high)) {
            $expected[] = ActionType::AllIn;
        }
        Assert::assertSame($expected, $legal->types);
        Assert::assertSame($minBet, $legal->minimumBetTarget);
        Assert::assertSame($minRaise, $legal->minimumRaiseTarget);

        if ($this->faultRandom->nextInt(1, 4) !== 1) {
            return;
        }
        $wrongPlayer = $seats[0]->playerId === $actor ? $seats[1]->playerId : $seats[0]->playerId;
        $invalid = [
            ['hand_id', new PlayerAction($hand->handId() . '-wrong', $turn, $actor, $expected[0])],
            ['turn_id', new PlayerAction($hand->handId(), $turn . '-stale', $actor, $expected[0])],
            ['wrong_actor', new PlayerAction($hand->handId(), $turn, $wrongPlayer, $expected[0])],
            ['above_stack', new PlayerAction($hand->handId(), $turn, $actor, $high === 0 ? ActionType::Bet : ActionType::Raise, $maximum + 1)],
        ];
        if ($owed > 0) {
            $invalid[] = ['check_facing_call', new PlayerAction($hand->handId(), $turn, $actor, ActionType::Check)];
        }
        if (in_array(ActionType::Raise, $expected, true) && $raiseSize > 1) {
            $invalid[] = ['below_min_raise', new PlayerAction($hand->handId(), $turn, $actor, ActionType::Raise, $high + $raiseSize - 1)];
        }
        if ($maximum > $high && !$canRaise) {
            $invalid[] = ['closed_raise_all_in', new PlayerAction($hand->handId(), $turn, $actor, ActionType::AllIn)];
        }
        if (!$canRespond && $maximum > $effective && $maximum <= $high) {
            $invalid[] = ['unmatchable_all_in', new PlayerAction($hand->handId(), $turn, $actor, ActionType::AllIn)];
        }

        [$kind, $fault] = $invalid[$this->faultRandom->nextInt(0, count($invalid) - 1)];
        $before = $this->snapshot($hand, $seats);
        $commands[] = [
            'invalid' => $kind, 'hand_id' => $fault->handId, 'turn_id' => $fault->turnId,
            'actor' => $fault->playerId, 'action' => $fault->type->value, 'target' => $fault->targetRoundTotal,
        ];
        ++$this->stats['illegal_injected'];
        try {
            $hand->act($fault);
            ++$this->stats['illegal_accepted'];
            Assert::fail("Illegal command accepted: {$kind}");
        } catch (InvalidAction) {
            ++$this->stats['illegal_rejected'];
            $this->injections[$kind] = ($this->injections[$kind] ?? 0) + 1;
            Assert::assertSame($before, $this->snapshot($hand, $seats));
        }
    }

    /** @return array{int, int, array<string, array{int, int}>} */
    private function roundTerms(PokerHand $hand, int $bigBlind): array
    {
        $high = 0;
        $raiseSize = $bigBlind;
        $lastAction = [];
        foreach ($hand->publicEvents() as $event) {
            if ($event->type === 'betting_round_started') {
                $high = $event->payload['phase'] === HandPhase::Preflop->value ? $bigBlind : 0;
                $raiseSize = $bigBlind;
                $lastAction = [];
            } elseif ($event->type === 'player_acted') {
                $newTotal = $event->payload['round_total'];
                if ($newTotal > $high) {
                    $increase = $newTotal - $high;
                    if ($increase >= $raiseSize) {
                        $raiseSize = $increase;
                    }
                    $high = $newTotal;
                }
                $lastAction[$event->payload['player_id']] = [$high, $raiseSize];
            }
        }
        return [$high, $raiseSize, $lastAction];
    }

    /** @param list<Seat> $seats */
    public function verifyLiveState(PokerHand $hand, array $seats): void
    {
        if ($hand->phase() !== HandPhase::Settled) {
            foreach ($seats as $seat) {
                $state = $hand->playerState($seat->playerId);
                Assert::assertGreaterThanOrEqual(0, min($state['stack'], $state['round_committed'], $state['net_committed']));
                if ($seat->stack !== $state['stack'] + $state['net_committed']) {
                    ++$this->stats['chip_drift'];
                    Assert::fail('In-flight chips do not match the opening stack.');
                }
            }
        }
        $this->verifyDeck($hand, $seats);
    }

    /** @param list<Seat> $seats */
    private function verifyDeck(PokerHand $hand, array $seats): void
    {
        $cards = [...$hand->boardCodes(), ...HandInspector::burnedCodes($hand), ...HandInspector::remainingCodes($hand)];
        foreach ($seats as $seat) {
            foreach ($hand->eventsVisibleTo($seat->playerId) as $event) {
                if ($event->type === 'hole_card_dealt') {
                    $cards[] = $event->payload['card'];
                }
            }
        }
        if (count($cards) !== 52 || count(array_unique($cards)) !== 52) {
            ++$this->stats['duplicate_cards'];
            Assert::fail('The hand does not account for 52 unique cards.');
        }
    }

    /** @param list<Seat> $seats */
    public function verifySettlement(PokerHand $hand, array $seats, int $smallBlind, int $bigBlind): void
    {
        $result = $hand->settlement();
        Assert::assertNotNull($result);
        Assert::assertNull($hand->currentPlayerId());
        Assert::assertNull($hand->turnId());
        $this->verifyDeck($hand, $seats);
        $expectedTotal = array_sum(array_column($seats, 'stack'));
        if ($expectedTotal !== array_sum(array_column($result->players, 'finalStack'))) {
            ++$this->stats['chip_drift'];
            Assert::fail('Settled chips do not match the opening total.');
        }
        $before = $this->snapshot($hand, $seats);
        foreach ($seats as $seat) {
            $player = $result->players[$seat->playerId];
            Assert::assertSame($player->grossCommitted - $player->uncalledReturned, $player->netCommitted);
            Assert::assertSame($player->openingStack - $player->netCommitted + $player->potAwarded, $player->finalStack);
            Assert::assertGreaterThanOrEqual(0, $player->finalStack);
            Assert::assertSame($player->finalStack, $hand->playerState($seat->playerId)['stack']);
        }
        $amountsByPlayer = array_fill_keys(array_column($seats, 'playerId'), 0);
        $tied = false;
        $total = 0;
        foreach ($result->potAwards as $award) {
            $amount = $award->pot->amount;
            $total += $amount;
            $layerTotal = 0;
            foreach ($award->pot->layers as $layer) {
                $contributors = [];
                $eligible = [];
                foreach ($result->players as $player) {
                    if ($player->netCommitted >= $layer->upperBound) {
                        $contributors[] = $player->playerId;
                        if (!$player->folded) {
                            $eligible[] = $player->playerId;
                        }
                    }
                }
                sort($contributors, SORT_STRING);
                sort($eligible, SORT_STRING);
                Assert::assertGreaterThanOrEqual(2, count($contributors));
                Assert::assertNotEmpty($eligible);
                Assert::assertSame($contributors, $layer->contributors);
                Assert::assertSame($eligible, $layer->eligiblePlayerIds);
                Assert::assertSame($eligible, $award->pot->eligiblePlayerIds);
                Assert::assertSame(($layer->upperBound - $layer->lowerBound) * count($contributors), $layer->amount);
                $layerTotal += $layer->amount;
            }
            Assert::assertSame($layerTotal, $amount);
            Assert::assertSame($amount, array_sum($award->amountsByPlayer));
            foreach ($award->amountsByPlayer as $id => $paid) {
                Assert::assertFalse($result->players[$id]->folded);
                Assert::assertContains((string) $id, $award->pot->eligiblePlayerIds);
                $amountsByPlayer[$id] += $paid;
            }
            $winnerCount = count($award->amountsByPlayer);
            Assert::assertGreaterThan(0, $winnerCount);
            $tied = $tied || $winnerCount > 1;
            $remainder = $amount % $winnerCount;
            if ($remainder > 0) {
                ++$this->stats['odd_chip_pots'];
                $winners = array_keys($award->amountsByPlayer);
                $button = $hand->buttonSeat();
                usort($winners, static function (int|string $left, int|string $right) use ($result, $button): int {
                    $leftSeat = $result->players[$left]->seatNumber;
                    $rightSeat = $result->players[$right]->seatNumber;
                    return [$leftSeat <= $button, $leftSeat] <=> [$rightSeat <= $button, $rightSeat];
                });
                $share = intdiv($amount, $winnerCount);
                foreach ($winners as $position => $playerId) {
                    Assert::assertSame($share + (int) ($position < $remainder), $award->amountsByPlayer[$playerId]);
                }
            }
        }
        Assert::assertSame(array_sum(array_column($result->players, 'netCommitted')), $total);
        foreach ($result->players as $player) {
            Assert::assertSame($amountsByPlayer[$player->playerId], $player->potAwarded);
        }
        $events = $hand->publicEvents();
        $types = array_column($events, 'type');
        if ($result !== $hand->settlement() || $before !== $this->snapshot($hand, $seats)
            || count(array_keys($types, 'hand_settled', true)) !== 1) {
            ++$this->stats['repeat_awards'];
            Assert::fail('Reading a completed hand changed the result, ledger or events.');
        }
        $reveal = array_search('all_in_cards_revealed', $types, true);
        $this->stats['auto_runouts'] += (int) ($reveal !== false && in_array('board_dealt', array_slice($types, $reveal + 1), true));
        $this->stats['uncontested_hands'] += (int) ($result->endReason === EndReason::Uncontested);
        $this->stats['side_pot_hands'] += (int) (count($result->potAwards) > 1);
        $this->stats['multi_side_pot_hands'] += (int) (count($result->potAwards) > 2);
        $this->stats['tie_hands'] += (int) $tied;
        ++$this->stats['hands'];
        $this->countAllIns($seats, $events, $smallBlind, $bigBlind);
    }

    private function countAllIns(array $seats, array $events, int $smallBlind, int $bigBlind): void
    {
        $remaining = array_column($seats, 'stack', 'playerId');
        foreach ($events as $event) {
            $data = $event->payload;
            if ($event->type === 'uncalled_returned') {
                $remaining[$data['player_id']] += $data['amount'];
                continue;
            }
            if ($event->type === 'blind_posted') {
                $small = $data['blind'] === 'small_blind';
                $amount = $data['amount'];
                $this->stats[$small ? 'short_small_blind' : 'short_big_blind'] += (int) ($amount < ($small ? $smallBlind : $bigBlind));
            } elseif ($event->type === 'player_acted') {
                $amount = $data['committed'];
            } else {
                continue;
            }
            if ($amount > 0 && ($remaining[$data['player_id']] -= $amount) === 0) {
                ++$this->stats['all_ins'];
                $this->stats['all_in_calls'] += (int) (
                    ($data['action'] ?? null) === ActionType::Call->value
                    || in_array($data['all_in_category'] ?? null, ['short_call', 'full_call'], true)
                );
            }
        }
    }

    public function verifyActionLimit(int $actions): void
    {
        if ($actions >= 500) {
            ++$this->stats['non_terminating'];
            Assert::fail('The hand exceeded 500 player actions.');
        }
    }

    public function finish(string $name, int $seed, int $hands, float $started): void
    {
        Assert::assertSame($hands, $this->stats['hands']);
        Assert::assertGreaterThan(0, $this->stats['illegal_injected']);
        Assert::assertSame($this->stats['illegal_injected'], $this->stats['illegal_rejected']);
        Assert::assertSame(0, $this->stats['illegal_accepted']);
        foreach (['all_ins', 'all_in_calls', 'side_pot_hands', 'multi_side_pot_hands', 'tie_hands', 'auto_runouts', 'uncontested_hands'] as $key) {
            Assert::assertGreaterThan(0, $this->stats[$key], "Simulation did not cover {$key}.");
        }
        if ($name === 'boundary') {
            foreach (['short_small_blind', 'short_big_blind', 'odd_chip_pots'] as $key) {
                Assert::assertGreaterThan(0, $this->stats[$key], "Boundary simulation did not cover {$key}.");
            }
            foreach (['hand_id', 'turn_id', 'wrong_actor', 'above_stack', 'below_min_raise', 'check_facing_call', 'closed_raise_all_in'] as $kind) {
                Assert::assertArrayHasKey($kind, $this->injections);
            }
        }
        fwrite(STDERR, PHP_EOL . json_encode([
            'simulation' => $name, 'seed' => $seed, 'seconds' => round(microtime(true) - $started, 3),
            ...$this->stats, 'injections_by_kind' => $this->injections,
        ], JSON_THROW_ON_ERROR) . PHP_EOL);
    }

    /** @param list<Seat> $seats */
    private function snapshot(PokerHand $hand, array $seats): array
    {
        return [
            $hand->currentPlayerId(), $hand->turnId(), $hand->phase(), $hand->boardCodes(),
            HandInspector::remainingCodes($hand), HandInspector::burnedCodes($hand), $hand->settlement(),
            $hand->currentBet(), $hand->lastFullRaiseSize(),
            array_map(static fn (Seat $seat): array => $hand->playerState($seat->playerId), $seats),
            array_map(static fn (Seat $seat): array => $hand->eventsVisibleTo($seat->playerId), $seats),
        ];
    }
}
