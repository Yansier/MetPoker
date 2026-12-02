<?php

declare(strict_types=1);

namespace MetPoker\Application\Funds;

use MetPoker\Application\ApplicationError;
use MetPoker\Application\Persistence\Audit;
use MetPoker\Application\Persistence\Ids;
use MetPoker\Application\Persistence\Store;
use MetPoker\Domain\Poker\Card\Card;
use MetPoker\Domain\Poker\Chip\ChipAmount;
use MetPoker\Domain\Poker\Exception\InvariantViolation;
use MetPoker\Domain\Poker\Game\EndReason;
use MetPoker\Domain\Poker\Game\HandPhase;
use MetPoker\Domain\Poker\Game\PokerHand;
use MetPoker\Domain\Poker\HandEvaluation\HandCategory;
use MetPoker\Domain\Poker\HandEvaluation\HandEvaluator;
use MetPoker\Domain\Poker\Pot\ContributionLayer;
use MetPoker\Domain\Poker\Settlement\PlayerSettlement;
use MetPoker\Domain\Poker\Settlement\SettlementResult;

/** Offline trusted-engine persistence. Client data cannot stand in for a PokerHand. */
final class HandSettlementService
{
    private readonly Ledger $ledger;

    public function __construct(
        private readonly Store $store,
        private readonly FundsService $funds,
        private readonly HoleCardsCipher $cipher,
        private readonly Audit $audit,
        private readonly Ids $ids,
        private readonly HandEvaluator $evaluator = new HandEvaluator(),
    ) {
        $this->ledger = new Ledger($store, $ids);
    }

    public function checkpoint(string $roomId, PokerHand $hand, int $now, array $botConfigurationSnapshot = []): array
    {
        $opening = $this->openingFromHand($hand);
        $handId = $hand->handId();
        return $this->store->write(function () use ($roomId, $hand, $handId, $now, $opening, $botConfigurationSnapshot): array {
            $previous = $this->store->one(
                'SELECT h.room_id,h.status,h.button_seat,h.config_snapshot,c.participant_stacks_json,c.checksum
                 FROM hands h JOIN hand_checkpoints c ON c.hand_id=h.id WHERE h.id=:hand',
                ['hand' => $handId],
            );
            $openingJson = Ledger::json($opening);
            if ($previous !== null) {
                $config = self::decode($previous['config_snapshot']);
                if ($previous['room_id'] !== $roomId || $previous['button_seat'] !== $hand->buttonSeat()
                    || $previous['participant_stacks_json'] !== $openingJson || $config['blinds'] !== $hand->blinds()
                    || ($botConfigurationSnapshot !== [] && $config['bots'] !== $botConfigurationSnapshot)
                    || !hash_equals($previous['checksum'], self::checkpointHash($roomId, $handId, $previous['button_seat'],
                        $previous['config_snapshot'], $openingJson))) {
                    throw new ApplicationError('IDEMPOTENCY_KEY_REUSED', 409);
                }
                return ['hand_id' => $handId, 'status' => $previous['status']];
            }

            if (!in_array($hand->phase(), [HandPhase::Preflop, HandPhase::Settled], true)) {
                throw new ApplicationError('ROOM_STATE_CONFLICT', 409);
            }
            foreach ($hand->publicEvents() as $event) {
                if ($event->type === 'player_acted') {
                    throw new ApplicationError('ROOM_STATE_CONFLICT', 409);
                }
            }
            $room = $this->normalRoom($roomId);
            if ($room['status'] === 'closed' || $this->store->one(
                "SELECT id FROM hands WHERE room_id=:room AND status='STARTED'", ['room' => $roomId],
            ) !== null) {
                throw new ApplicationError('ROOM_STATE_CONFLICT', 409);
            }
            $roomConfig = self::decode($room['config_json']);
            $blinds = $hand->blinds();
            if (($roomConfig['small_blind'] ?? $blinds['small']) !== $blinds['small']
                || ($roomConfig['big_blind'] ?? $blinds['big']) !== $blinds['big']) {
                throw new ApplicationError('ROOM_STATE_CONFLICT', 409);
            }
            $bots = $this->checkOpeningSeats($roomId, $opening);
            if ($botConfigurationSnapshot !== [] && $bots !== $botConfigurationSnapshot) {
                throw new ApplicationError('VERSION_CONFLICT', 409);
            }
            $config = Ledger::json(['blinds' => $blinds, 'room' => (object) $roomConfig, 'bots' => (object) $bots]);
            $sequence = $this->store->one(
                'SELECT COALESCE(MAX(sequential_no),0)+1 AS value FROM hands WHERE room_id=:room',
                ['room' => $roomId],
            )['value'];
            $this->store->execute(
                "INSERT INTO hands(id,room_id,sequential_no,type,status,config_snapshot,button_seat,started_at)
                 VALUES (:hand,:room,:sequence,'normal','STARTED',:config,:button,:now)",
                ['hand' => $handId, 'room' => $roomId, 'sequence' => $sequence, 'config' => $config,
                    'button' => $hand->buttonSeat(), 'now' => $now],
            );
            $this->store->execute(
                'INSERT INTO hand_checkpoints(hand_id,participant_stacks_json,checksum,created_at)
                 VALUES (:hand,:opening,:checksum,:now)',
                ['hand' => $handId, 'opening' => $openingJson, 'now' => $now,
                    'checksum' => self::checkpointHash($roomId, $handId, $hand->buttonSeat(), $config, $openingJson)],
            );
            foreach ($opening as $player) {
                $this->store->execute(
                    'INSERT INTO hand_participants(hand_id,player_id,seat_no,opening_stack)
                     VALUES (:hand,:player_id,:seat_no,:opening_stack)',
                    ['hand' => $handId, ...$player],
                );
            }
            $this->store->execute("UPDATE rooms SET status='active',version=version+1 WHERE id=:room", ['room' => $roomId]);
            return ['hand_id' => $handId, 'status' => 'STARTED'];
        });
    }

    public function settle(string $roomId, PokerHand $hand, string $settlementKey, int $now): array
    {
        return ($this->prepareSettlement($roomId, $hand, $settlementKey, $now))();
    }

    /** Prepare awards, ciphertext and the transaction ID once, outside the retryable write. */
    public function prepareSettlement(
        string $roomId, PokerHand $hand, string $settlementKey, int $now, bool $advanceRoomVersion = true,
    ): \Closure
    {
        $result = $hand->settlement();
        if ($result === null || $hand->phase() !== HandPhase::Settled || $result->handId !== $hand->handId()
            || $settlementKey === '' || strlen($settlementKey) > 200 || preg_match('//u', $settlementKey) !== 1
            || preg_match('/[\x00-\x1F\x7F]/', $settlementKey) === 1) {
            throw new ApplicationError('RULE_VIOLATION', 422);
        }
        $opening = $this->openingFromHand($hand);
        $roles = [];
        foreach ($opening as $participant) {
            $player = $participant['player_id'];
            $row = $this->store->one('SELECT kind FROM players WHERE id=?', [$player]);
            if ($row === null) {
                throw new InvariantViolation('An engine participant has no persisted player.');
            }
            $roles[$player] = $row['kind'];
        }
        $data = $this->settlementData($hand, $result, $opening, $roles);
        $privateRows = [];
        foreach ($data['private'] as $player => $cards) {
            $privateRows[$player] = $this->cipher->encrypt($result->handId, (string) $player, $cards);
        }
        $transactionId = $this->ids->newId('txn');
        return fn (): array => $this->store->write(function () use (
            $roomId, $hand, $result, $settlementKey, $now, $opening, $roles, $data, $privateRows, $transactionId, $advanceRoomVersion,
        ): array {
            $state = $this->handState($roomId, $result->handId);
            $checkpoint = $this->validatedCheckpoint($state);
            $config = self::decode($state['config_snapshot']);
            if ($state['status'] === 'VOIDED' || $opening !== $checkpoint
                || $hand->buttonSeat() !== $state['button_seat'] || $hand->blinds() !== $config['blinds']) {
                throw new ApplicationError('ROOM_STATE_CONFLICT', 409);
            }
            $prior = $this->store->one(
                'SELECT hand_id,settlement_key,fingerprint,fingerprint_key_id,transaction_id
                 FROM hand_settlements WHERE hand_id=:hand OR settlement_key=:key ORDER BY hand_id LIMIT 1',
                ['hand' => $result->handId, 'key' => $settlementKey],
            );
            if ($prior !== null && ($prior['hand_id'] !== $result->handId || $prior['settlement_key'] !== $settlementKey)) {
                throw new ApplicationError('IDEMPOTENCY_KEY_REUSED', 409);
            }

            $persistedRoles = [];
            foreach ($this->store->all(
                'SELECT p.id,p.kind FROM players p JOIN hand_participants hp ON hp.player_id=p.id WHERE hp.hand_id=:hand',
                ['hand' => $result->handId],
            ) as $row) {
                $persistedRoles[$row['id']] = $row['kind'];
            }
            if ($persistedRoles != $roles) {
                throw new InvariantViolation('Prepared roles differ from the persisted hand participants.');
            }
            $fingerprintKey = $prior['fingerprint_key_id'] ?? $this->cipher->keyId;
            $fingerprint = $this->cipher->settlementFingerprint($fingerprintKey, [
                $roomId, $result->handId, $result->endReason->value, $result->board,
                $data['participants'], $data['pots'], (object) $data['public'], $data['events'],
                (object) $data['private'], (object) $data['categories'],
            ]);
            if ($prior !== null) {
                if ($state['status'] !== 'SETTLED' || !hash_equals($prior['fingerprint'], $fingerprint)) {
                    throw new ApplicationError('IDEMPOTENCY_KEY_REUSED', 409);
                }
                return ['hand_id' => $result->handId, 'status' => 'SETTLED', 'transaction_id' => $prior['transaction_id']];
            }
            if ($state['status'] !== 'STARTED' || $now < $state['started_at']) {
                throw new ApplicationError('ROOM_STATE_CONFLICT', 409);
            }
            $this->normalRoom($roomId);
            $entries = $this->applySettlement($roomId, $result, $data, $privateRows, $now, $advanceRoomVersion);
            $receipt = $this->ledger->record(
                'HAND_SETTLEMENT', [$result->handId], [$settlementKey, $fingerprint],
                ['hand_id' => $result->handId, 'status' => 'SETTLED'], $entries, $now, 'system', transactionId: $transactionId,
            );
            $this->store->execute(
                'INSERT INTO hand_settlements(hand_id,settlement_key,fingerprint,fingerprint_key_id,transaction_id,
                    opening_total,final_total,committed_at)
                 VALUES (:hand,:key,:fingerprint,:key_id,:transaction,:total,:total,:now)',
                ['hand' => $result->handId, 'key' => $settlementKey, 'fingerprint' => $fingerprint,
                    'key_id' => $fingerprintKey, 'transaction' => $receipt['transaction_id'], 'total' => $data['total'], 'now' => $now],
            );
            return $receipt;
        });
    }

    /** Marks only an uncommitted STARTED hand as void. Escrow never moved while the hand was in progress. */
    public function voidHand(string $roomId, string $handId, int $now): array
    {
        return $this->store->write(function () use ($roomId, $handId, $now): array {
            $state = $this->handState($roomId, $handId);
            if ($state['status'] !== 'STARTED') {
                return ['hand_id' => $handId, 'status' => $state['status']];
            }
            if ($now < $state['started_at'] || $this->store->one(
                'SELECT hand_id FROM hand_settlements WHERE hand_id=:hand', ['hand' => $handId],
            ) !== null) {
                throw new InvariantViolation('Recovery found an inconsistent settlement barrier.');
            }
            foreach ($this->validatedCheckpoint($state) as $player) {
                $this->checkedEscrow($roomId, $player['player_id'], $player['opening_stack']);
            }
            $this->store->execute(
                "UPDATE hands SET status='VOIDED',completed_at=:now WHERE id=:hand AND status='STARTED'",
                ['now' => $now, 'hand' => $handId],
            );
            $key = hash('sha256', Ledger::json(['recovery', $handId]));
            $this->store->execute(
                "INSERT INTO recovery_runs(recovery_key,hand_id,room_id,outcome,created_at)
                 VALUES (:key,:hand,:room,'VOIDED',:now)",
                ['key' => $key, 'hand' => $handId, 'room' => $roomId, 'now' => $now],
            );
            $this->store->execute(
                "UPDATE rooms SET status='between_hands',version=version+1 WHERE id=:room AND status='active'",
                ['room' => $roomId],
            );
            $this->audit->record('system', null, 'hand.recover', 'hand', $handId, ['room_id' => $roomId, 'status' => 'VOIDED']);
            return ['hand_id' => $handId, 'status' => 'VOIDED'];
        });
    }

    private function applySettlement(
        string $room, SettlementResult $result, array $data, array $privateRows, int $now, bool $advanceRoomVersion,
    ): array
    {
        $hand = $result->handId;
        $entries = [];
        foreach ($data['participants'] as $participant) {
            $player = $participant['player_id'];
            $opening = $participant['opening_stack'];
            $escrow = $this->checkedEscrow($room, $player, $opening);
            $balance = $participant['final_stack'];
            if ($this->store->execute(
                'UPDATE table_escrows SET balance=:balance,version=version+1,updated_at=:now
                 WHERE room_id=:room AND player_id=:player AND version=:version',
                ['balance' => $balance, 'now' => $now, 'room' => $room, 'player' => $player, 'version' => $escrow['version']],
            ) !== 1) {
                throw new ApplicationError('VERSION_CONFLICT', 409);
            }
            $entries[] = Ledger::entry('escrow', $player, $room, $participant['net_game_profit'], $balance);
            if ($this->store->execute(
                'UPDATE hand_participants SET gross_committed=:gross_committed,uncalled_returned=:uncalled_returned,
                    net_committed=:net_committed,pot_awarded=:pot_awarded,final_stack=:final_stack,net_game_profit=:net_game_profit,
                    folded=:folded WHERE hand_id=:hand AND player_id=:player_id AND final_stack IS NULL',
                [
                    'hand' => $hand, 'player_id' => $player, 'gross_committed' => $participant['gross_committed'],
                    'uncalled_returned' => $participant['uncalled_returned'], 'net_committed' => $participant['net_committed'],
                    'pot_awarded' => $participant['pot_awarded'], 'final_stack' => $balance,
                    'net_game_profit' => $participant['net_game_profit'], 'folded' => $participant['folded'],
                ],
            ) !== 1) {
                throw new InvariantViolation('Participant result was already written or missing.');
            }

            $this->recordStats($participant, isset($data['split'][$player]), $data['categories'][$player] ?? null);
            $this->funds->refreshPeakAssets($player);
        }
        foreach ($data['pots'] as $pot) {
            $this->store->execute(
                'INSERT INTO pots(hand_id,pot_no,amount,eligible_player_ids_json,raw_layers_json)
                 VALUES (:hand,:pot,:amount,:eligible,:layers)',
                ['hand' => $hand, 'pot' => $pot['pot_no'], 'amount' => $pot['amount'],
                    'eligible' => Ledger::json($pot['eligible_player_ids']), 'layers' => Ledger::json($pot['raw_layers'])],
            );
            foreach ($pot['awards'] as $player => $amount) {
                $this->store->execute(
                    'INSERT INTO pot_awards(hand_id,pot_no,player_id,amount) VALUES (:hand,:pot,:player,:amount)',
                    ['hand' => $hand, 'pot' => $pot['pot_no'], 'player' => (string) $player, 'amount' => $amount],
                );
            }
        }
        if ($this->store->execute(
            "UPDATE hands SET status='SETTLED',completed_at=:now,end_reason=:reason,board_json=:board,public_events_json=:events
             WHERE id=:hand AND status='STARTED'",
            ['now' => $now, 'reason' => $result->endReason->value, 'board' => Ledger::json($result->board),
                'events' => Ledger::json($data['events']), 'hand' => $hand],
        ) !== 1) {
            throw new InvariantViolation('Cannot complete a hand twice.');
        }
        foreach ($data['public'] as $player => $cards) {
            $this->store->execute(
                'INSERT INTO public_revealed_cards(hand_id,player_id,cards_json) VALUES (:hand,:player,:cards)',
                ['hand' => $hand, 'player' => (string) $player, 'cards' => Ledger::json($cards)],
            );
        }
        foreach ($privateRows as $player => $encrypted) {
            $this->store->execute(
                'INSERT INTO private_hole_cards_encrypted(hand_id,player_id,key_id,nonce,ciphertext)
                 VALUES (:hand,:player,:key_id,:nonce,:ciphertext)',
                ['hand' => $hand, 'player' => (string) $player, ...$encrypted],
            );
        }
        $this->store->execute("UPDATE rooms SET status='between_hands',version=version+:advance WHERE id=:room",
            ['advance' => (int) $advanceRoomVersion, 'room' => $room]);
        return $entries;
    }

    private function recordStats(array $participant, bool $split, ?string $category): void
    {
        $player = $participant['player_id'];
        $net = $participant['net_game_profit'];
        $stats = $this->funds->statistics($player);
        $totalNet = $stats['net_game_profit'] + $net;
        if ($totalNet < -ChipAmount::MAXIMUM || $totalNet > ChipAmount::MAXIMUM) {
            throw new InvariantViolation('Player lifetime net game profit exceeds the bounds.');
        }
        $this->store->execute(
            'UPDATE player_stats SET hands_played=hands_played+1,hands_won=hands_won+:win,split_pot_hands=split_pot_hands+:split,
                    net_game_profit=:net,max_win=max(max_win,:game_win),max_loss=max(max_loss,:game_loss),version=version+1
             WHERE player_id=:player',
            ['win' => (int) ($participant['pot_awarded'] > 0), 'split' => (int) $split, 'net' => $totalNet,
                'game_win' => max(0, $net), 'game_loss' => max(0, -$net), 'player' => $player],
        );
        if ($category !== null) {
            $this->store->execute(
                'INSERT INTO hand_type_stats(player_id,hand_category,hand_count) VALUES (:player,:category,1)
                 ON CONFLICT(player_id,hand_category) DO UPDATE SET hand_count=hand_count+1',
                compact('player', 'category'),
            );
        }
    }

    private function settlementData(PokerHand $hand, SettlementResult $result, array $checkpoint, array $roles): array
    {
        if (count($roles) !== count($checkpoint) || count($result->players) !== count($checkpoint)) {
            throw new InvariantViolation('Engine and persisted participant counts differ.');
        }
        $openingTotal = $finalTotal = $netTotal = $awardTotal = 0;
        $participants = $private = $categories = [];
        $byPlayer = [];
        $board = array_map(Card::fromString(...), $result->board);
        $showdown = $result->endReason === EndReason::Showdown;
        if (($showdown && count($board) !== 5) || (!$showdown && $result->revealedHoleCards !== [])) {
            throw new InvariantViolation('Unexpected board or reveal for the engine end reason.');
        }
        foreach ($checkpoint as $opening) {
            $player = $opening['player_id'];
            $outcome = $result->players[$player] ?? throw new InvariantViolation('Missing engine participant result.');
            $row = $this->participantData($opening, $outcome);
            $participants[] = $row;
            $byPlayer[$player] = $row;
            $openingTotal = ChipAmount::add($openingTotal, $row['opening_stack']);
            $finalTotal = ChipAmount::add($finalTotal, $row['final_stack']);
            $netTotal = ChipAmount::add($netTotal, $row['net_committed']);
            $awardTotal = ChipAmount::add($awardTotal, $row['pot_awarded']);
            if (($result->uncalledReturns[$player] ?? 0) !== $row['uncalled_returned']) {
                throw new InvariantViolation('Refund does not match the engine participant result.');
            }
            $cards = $this->dealtCards($hand, $player);
            if (isset($result->revealedHoleCards[$player]) && ($outcome->folded || $result->revealedHoleCards[$player] !== $cards)) {
                throw new InvariantViolation('Public reveal does not match the eligible participant.');
            }
            if (($roles[$player] ?? null) === 'human') {
                $private[$player] = $cards;
            }
            if ($showdown && isset($result->revealedHoleCards[$player])) {
                $rank = $this->evaluator->evaluate([...$board, ...array_map(Card::fromString(...), $cards)]);
                $categories[$player] = $rank->isRoyalFlush() ? 'royal_flush' : match ($rank->category) {
                    HandCategory::HighCard => 'high_card',
                    HandCategory::OnePair => 'one_pair',
                    HandCategory::TwoPair => 'two_pair',
                    HandCategory::ThreeOfAKind => 'three_of_a_kind',
                    HandCategory::Straight => 'straight',
                    HandCategory::Flush => 'flush',
                    HandCategory::FullHouse => 'full_house',
                    HandCategory::FourOfAKind => 'four_of_a_kind',
                    HandCategory::StraightFlush => 'straight_flush',
                };
            }
        }
        if ($openingTotal !== $finalTotal || $netTotal !== $awardTotal
            || array_diff_key($result->revealedHoleCards, $byPlayer) !== [] || array_diff_key($result->uncalledReturns, $byPlayer) !== []) {
            throw new InvariantViolation('Settlement input fails aggregate accounting.');
        }
        [$pots, $split] = $this->potData($result, $byPlayer, $netTotal);
        $events = [];
        foreach ($hand->publicEvents() as $event) {
            if ($event->privateForPlayerId !== null || $event->type === 'hole_card_dealt') {
                throw new InvariantViolation('Public history contains a private event.');
            }
            $events[] = ['type' => $event->type, 'payload' => $event->jsonSerialize()['payload']];
        }
        $public = $result->revealedHoleCards;
        return ['total' => $openingTotal, ...compact('participants', 'private', 'public', 'categories', 'split', 'pots', 'events')];
    }

    private function participantData(array $opening, PlayerSettlement $result): array
    {
        if ($result->playerId !== $opening['player_id'] || $result->seatNumber !== $opening['seat_no']
            || $result->openingStack !== $opening['opening_stack']) {
            throw new InvariantViolation('Engine participant differs from opening checkpoint.');
        }
        foreach ([$result->grossCommitted, $result->uncalledReturned, $result->netCommitted, $result->potAwarded, $result->finalStack] as $amount) {
            ChipAmount::assert($amount);
        }
        if ($result->netCommitted !== $result->grossCommitted - $result->uncalledReturned
            || $result->netGameProfit !== $result->potAwarded - $result->netCommitted
            || $result->netGameProfit !== $result->finalStack - $result->openingStack
            || ($result->folded && $result->potAwarded !== 0)) {
            throw new InvariantViolation('Engine participant accounting is inconsistent.');
        }
        return [
            ...$opening, 'gross_committed' => $result->grossCommitted, 'uncalled_returned' => $result->uncalledReturned,
            'net_committed' => $result->netCommitted, 'pot_awarded' => $result->potAwarded,
            'final_stack' => $result->finalStack, 'net_game_profit' => $result->netGameProfit, 'folded' => (int) $result->folded,
        ];
    }

    private function potData(SettlementResult $result, array $participants, int $netTotal): array
    {
        $pots = $split = $sumAwards = [];
        $potTotal = 0;
        foreach ($result->potAwards as $number => $award) {
            $pot = $award->pot;
            $paid = 0;
            foreach ($award->amountsByPlayer as $player => $amount) {
                $player = (string) $player;
                if (!in_array($player, $pot->eligiblePlayerIds, true) || !isset($participants[$player])
                    || $participants[$player]['folded'] !== 0 || $amount <= 0) {
                    throw new InvariantViolation('An ineligible player was awarded a pot.');
                }
                $sumAwards[$player] = ChipAmount::add($sumAwards[$player] ?? 0, $amount);
                $paid = ChipAmount::add($paid, $amount);
                if (count($award->amountsByPlayer) > 1) {
                    $split[$player] = true;
                }
            }
            if ($paid === 0 || $paid !== $pot->amount) {
                throw new InvariantViolation('Pot amount differs from awards.');
            }
            $potTotal = ChipAmount::add($potTotal, $pot->amount);
            $pots[] = [
                'pot_no' => $number, 'amount' => $pot->amount, 'eligible_player_ids' => $pot->eligiblePlayerIds,
                'raw_layers' => array_map(static fn (ContributionLayer $layer): array => [
                    'lower_bound' => $layer->lowerBound, 'upper_bound' => $layer->upperBound,
                    'amount' => $layer->amount, 'contributors' => $layer->contributors,
                    'eligible_player_ids' => $layer->eligiblePlayerIds,
                ], $pot->layers),
                'awards' => $award->amountsByPlayer,
            ];
        }
        if ($potTotal !== $netTotal) {
            throw new InvariantViolation('Aggregate pot total differs from net commitments.');
        }
        foreach ($participants as $player => $row) {
            if (($sumAwards[$player] ?? 0) !== $row['pot_awarded']) {
                throw new InvariantViolation('Participant award differs from their combined share of the pots.');
            }
        }
        return [$pots, $split];
    }

    private function checkedEscrow(string $room, string $player, int $expectedOpening): array
    {
        $escrow = $this->funds->escrow($room, $player);
        $lastEntry = $this->store->one(
            "SELECT balance_after FROM ledger_entries WHERE account_kind='escrow' AND room_id=:room AND player_id=:player
             ORDER BY id DESC LIMIT 1",
            compact('room', 'player'),
        );
        if ($escrow['balance'] !== $expectedOpening || ($lastEntry['balance_after'] ?? null) !== $expectedOpening) {
            throw new InvariantViolation('Escrow no longer agrees with the opening stack and ledger.');
        }
        return $escrow;
    }

    private function checkOpeningSeats(string $room, array $opening): array
    {
        $snapshot = [];
        $hasHuman = false;
        foreach ($opening as $player) {
            $id = $player['player_id'];
            $row = $this->store->one(
                "SELECT p.kind,p.enabled,a.status AS account_status,a.must_change_password,b.version,b.profile_json,b.enabled AS bot_enabled
                 FROM room_seats r JOIN players p ON p.id=r.player_id
                 LEFT JOIN accounts a ON a.id=p.account_id LEFT JOIN bot_profiles b ON b.player_id=p.id
                 WHERE r.room_id=:room AND r.seat_no=:seat AND r.player_id=:player AND r.status='occupied'",
                ['room' => $room, 'seat' => $player['seat_no'], 'player' => $id],
            );
            if ($row === null || $row['enabled'] !== 1
                || ($row['kind'] === 'human' && ($row['account_status'] !== 'active' || $row['must_change_password'] !== 0))) {
                throw new ApplicationError('ROOM_STATE_CONFLICT', 409);
            }
            $hasHuman = $hasHuman || $row['kind'] === 'human';
            if ($row['kind'] === 'bot') {
                if ($row['bot_enabled'] !== 1 || $row['profile_json'] === null) {
                    throw new ApplicationError('ROOM_STATE_CONFLICT', 409);
                }
                $snapshot[$id] = [
                    'version' => $row['version'], 'enabled' => true,
                    'profile' => self::decode($row['profile_json']),
                ];
            }
            $this->checkedEscrow($room, $id, $player['opening_stack']);
        }
        if (!$hasHuman) {
            throw new ApplicationError('ROOM_STATE_CONFLICT', 409);
        }
        return $snapshot;
    }

    /** @return list<array{player_id:string,seat_no:int,opening_stack:int}> */
    private function openingFromHand(PokerHand $hand): array
    {
        $result = $hand->settlement();
        $opening = [];
        foreach ($hand->publicSeats() as $seat => $player) {
            $amount = $result?->players[$player]->openingStack;
            if ($amount === null) {
                $state = $hand->playerState($player);
                $amount = ChipAmount::add($state['stack'], $state['net_committed']);
            }
            $opening[] = ['player_id' => $player, 'seat_no' => $seat, 'opening_stack' => $amount];
        }
        return $opening;
    }

    private function dealtCards(PokerHand $hand, string $player): array
    {
        $cards = [];
        foreach ($hand->eventsVisibleTo($player) as $event) {
            if ($event->type === 'hole_card_dealt' && $event->privateForPlayerId === $player) {
                $cards[$event->payload['card_index']] = $event->payload['card'];
            }
        }
        HoleCardsCipher::checkCards($cards);
        return $cards;
    }

    private function normalRoom(string $room): array
    {
        $row = $this->store->one(
            'SELECT status,type,config_json FROM rooms WHERE id=:room', compact('room'),
        );
        if ($row === null || $row['type'] !== 'normal' || $row['status'] === 'quarantined') {
            throw new ApplicationError('ROOM_STATE_CONFLICT', 409);
        }
        return $row;
    }

    private function handState(string $room, string $hand): array
    {
        return $this->store->one(
            "SELECT h.id,h.room_id,h.status,h.button_seat,h.started_at,h.config_snapshot,c.participant_stacks_json,c.checksum
             FROM hands h JOIN hand_checkpoints c ON c.hand_id=h.id JOIN rooms r ON r.id=h.room_id
             WHERE h.id=:hand AND h.room_id=:room AND h.type='normal' AND r.type='normal'",
            compact('room', 'hand'),
        ) ?? throw new ApplicationError('RESOURCE_NOT_FOUND', 404);
    }

    private function validatedCheckpoint(array $state): array
    {
        if (!hash_equals($state['checksum'], self::checkpointHash($state['room_id'], $state['id'], $state['button_seat'],
            $state['config_snapshot'], $state['participant_stacks_json']))) {
            throw new InvariantViolation('Opening checkpoint checksum mismatch.');
        }
        $opening = self::decode($state['participant_stacks_json']);
        $rows = $this->store->all(
            'SELECT player_id,seat_no,opening_stack FROM hand_participants WHERE hand_id=:hand ORDER BY seat_no',
            ['hand' => $state['id']],
        );
        if ($opening !== $rows) {
            throw new InvariantViolation('Persisted participants do not match the opening checkpoint.');
        }
        return $opening;
    }

    private static function decode(string $json): array
    {
        return json_decode($json, true, flags: JSON_THROW_ON_ERROR);
    }

    private static function checkpointHash(string $room, string $hand, int $button, string $config, string $opening): string
    {
        return hash('sha256', Ledger::json([$room, $hand, $button, $config, $opening]));
    }
}
