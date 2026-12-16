<?php

declare(strict_types=1);

namespace MetPoker\Application\Funds;

use MetPoker\Application\ApplicationError;
use MetPoker\Application\Persistence\Audit;
use MetPoker\Application\Persistence\Ids;
use MetPoker\Application\Persistence\Store;
use MetPoker\Domain\Bot\BuyIn\RebuyOutcome;
use MetPoker\Domain\Bot\BuyIn\RebuyPlan;
use MetPoker\Domain\Poker\Chip\ChipAmount;
use MetPoker\Domain\Poker\Exception\InvariantViolation;

final class FundsService
{
    private readonly Ledger $ledger;

    public function __construct(
        private readonly Store $store,
        Ids $ids,
        private readonly Audit $audit,
    ) {
        $this->ledger = new Ledger($store, $ids);
    }

    public function initialGrant(
        string $playerId,
        int $amount,
        int $now,
        string $actorKind = 'system',
        ?string $actorAccountId = null,
    ): array {
        self::checkAmount($amount, allowZero: true);
        return $this->store->write(function () use ($playerId, $amount, $now, $actorKind, $actorAccountId): array {
            $this->assertPermanentPlayer($playerId, requireEnabled: false);
            $scope = [$playerId];
            $payload = [$amount];
            $previous = $this->ledger->replay('INITIAL_GRANT', $scope, $payload);
            if ($previous !== null) {
                return $previous;
            }
            $this->assertSupplyChange($amount);
            $this->store->execute(
                'INSERT INTO wallets(player_id,balance,updated_at) VALUES (:player,:balance,:now)',
                ['player' => $playerId, 'balance' => $amount, 'now' => $now],
            );
            $this->store->execute(
                'INSERT INTO player_stats(player_id,peak_assets) VALUES (:player,:balance)',
                ['player' => $playerId, 'balance' => $amount],
            );
            return $this->ledger->record(
                'INITIAL_GRANT', $scope, $payload, ['balance' => $amount, 'version' => 0],
                [Ledger::entry('wallet', $playerId, null, $amount, $amount), Ledger::entry('system', null, null, -$amount, null)],
                $now, $actorKind, $actorAccountId,
            );
        });
    }

    public function buyIn(
        string $roomId,
        string $playerId,
        int $seatNo,
        int $amount,
        string $operationId,
        int $expectedRoomVersion,
        int $now,
    ): array {
        return $this->moveToTable(
            'BUY_IN', $roomId, $playerId, $seatNo, $amount, $operationId, $expectedRoomVersion, $now,
        );
    }

    public function topUp(
        string $roomId,
        string $playerId,
        int $amount,
        string $operationId,
        int $expectedRoomVersion,
        int $now,
    ): array {
        return $this->moveToTable(
            'TOP_UP', $roomId, $playerId, null, $amount, $operationId, $expectedRoomVersion, $now,
        );
    }

    public function autoRebuyBot(
        string $roomId,
        string $playerId,
        string $operationId,
        int $expectedRoomVersion,
        int $now,
    ): array {
        self::assertOperationId($operationId);
        return $this->store->write(function () use ($roomId, $playerId, $operationId, $expectedRoomVersion, $now): array {
            $player = $this->assertPermanentPlayer($playerId);
            if ($player['kind'] !== 'bot') {
                throw new ApplicationError('FORBIDDEN', 403);
            }
            $receipt = $this->rebuyDecision($roomId, $playerId, $operationId);
            if ($receipt !== null) {
                if ($receipt['expected_room_version'] !== $expectedRoomVersion) {
                    throw new ApplicationError('IDEMPOTENCY_KEY_REUSED', 409);
                }
                return ['outcome' => $receipt['outcome'], 'amount' => 0];
            }
            $scope = [$roomId, $playerId, $operationId];
            $previous = $this->ledger->replayTableMove('TOP_UP', $scope, ['bot_rebuy', $expectedRoomVersion]);
            if ($previous !== null) {
                return $previous;
            }
            $room = $this->mutableNormalRoom($roomId, $expectedRoomVersion);
            $this->requireOccupiedSeat($roomId, $playerId);
            $escrow = $this->escrow($roomId, $playerId);
            $wallet = $this->wallet($playerId);
            [$minimum, $default, $maximum] = $this->buyInBounds($room);
            $plan = RebuyPlan::ordinary($escrow['balance'], $wallet['balance'], $minimum, $default, $maximum);
            if ($plan->outcome !== RebuyOutcome::WalletBuyIn) {
                $this->store->execute(
                    'INSERT INTO bot_rebuy_decisions(room_id,player_id,operation_id,expected_room_version,outcome,created_at)
                     VALUES (:room,:player,:operation,:version,:outcome,:now)',
                    ['room' => $roomId, 'player' => $playerId, 'operation' => $operationId,
                        'version' => $expectedRoomVersion, 'outcome' => $plan->outcome->value, 'now' => $now],
                );
                return ['outcome' => $plan->outcome->value, 'amount' => 0];
            }
            return $this->moveToTable(
                'TOP_UP', $roomId, $playerId, null, $plan->chips, $operationId, $expectedRoomVersion, $now,
                autoRebuy: true,
            );
        });
    }

    private function rebuyDecision(string $room, string $player, string $operation): ?array
    {
        return $this->store->one(
            'SELECT expected_room_version,outcome FROM bot_rebuy_decisions
             WHERE room_id=:room AND player_id=:player AND operation_id=:operation',
            compact('room', 'player', 'operation'),
        );
    }

    public function returnEscrow(string $roomId, string $playerId, string $operationId, int $now): array
    {
        self::assertOperationId($operationId);
        return $this->store->write(function () use ($roomId, $playerId, $operationId, $now): array {
            $scope = [$roomId, $playerId, $operationId];
            $previous = $this->ledger->replay('LEAVE_RETURN', $scope, []);
            if ($previous !== null) {
                return $previous;
            }
            $room = $this->mutableNormalRoom($roomId, allowClosed: true);
            $this->requireOccupiedSeat($roomId, $playerId, allowPending: true);
            $wallet = $this->wallet($playerId);
            $escrow = $this->escrow($roomId, $playerId);
            $this->ledger->assertBalance('wallet', $playerId, null, $wallet['balance']);
            $this->ledger->assertBalance('escrow', $playerId, $roomId, $escrow['balance']);
            $walletAfter = ChipAmount::add($wallet['balance'], $escrow['balance']);
            $this->updateWallet($playerId, $walletAfter, $wallet['version'], $now);
            $this->updateEscrow($roomId, $playerId, 0, $escrow['version'], $now);
            $this->store->execute(
                "UPDATE room_seats SET status='vacated', updated_at=:now
                 WHERE room_id=:room AND player_id=:player AND status IN ('occupied','pending_leave')",
                ['now' => $now, 'room' => $roomId, 'player' => $playerId],
            );
            $this->bumpRoomVersion($room);
            $this->refreshPeakAssets($playerId);
            $response = [
                'amount' => $escrow['balance'], 'wallet_balance' => $walletAfter,
                'escrow_balance' => 0, 'room_version' => $room['version'] + 1,
            ];
            return $this->ledger->record('LEAVE_RETURN', $scope, [], $response, [
                Ledger::entry('escrow', $playerId, $roomId, -$escrow['balance'], 0),
                Ledger::entry('wallet', $playerId, null, $escrow['balance'], $walletAfter),
            ], $now, 'system');
        });
    }

    public function adminAdjust(
        string $adminAccountId,
        string $playerId,
        int $delta,
        string $reason,
        string $operationId,
        int $now,
    ): array {
        $reason = trim($reason);
        if ($delta === 0 || $delta < -ChipAmount::MAXIMUM || $delta > ChipAmount::MAXIMUM
            || $reason === '' || strlen($reason) > 1024 || preg_match('//u', $reason) !== 1
            || preg_match('/[\x00-\x1F\x7F]/', $reason) === 1) {
            throw new ApplicationError('VALIDATION_ERROR');
        }
        self::assertOperationId($operationId);
        return $this->store->write(function () use ($adminAccountId, $playerId, $delta, $reason, $operationId, $now): array {
            $admin = $this->store->one(
                "SELECT id FROM accounts WHERE id=:id AND role='admin' AND status='active' AND must_change_password=0",
                ['id' => $adminAccountId],
            );
            if ($admin === null) {
                throw new ApplicationError('FORBIDDEN', 403);
            }
            $scope = [$adminAccountId, $operationId];
            $payload = [$playerId, $delta, $reason];
            $previous = $this->ledger->replay('ADMIN_ADJUSTMENT', $scope, $payload);
            if ($previous !== null) {
                return $previous;
            }
            $wallet = $this->wallet($playerId);
            $this->ledger->assertBalance('wallet', $playerId, null, $wallet['balance']);
            if ($wallet['balance'] + $delta < 0) {
                throw new ApplicationError('INSUFFICIENT_WALLET_BALANCE', 409);
            }
            $this->assertSupplyChange($delta);
            $balance = ChipAmount::add($wallet['balance'], $delta);
            $this->updateWallet($playerId, $balance, $wallet['version'], $now);
            $stats = $this->statsRow($playerId);
            $grants = ChipAmount::add($stats['admin_grants'], max(0, $delta));
            $deductions = ChipAmount::add($stats['admin_deductions'], max(0, -$delta));
            $this->store->execute(
                'UPDATE player_stats SET admin_grants=:grants, admin_deductions=:deductions, version=version+1 WHERE player_id=:player',
                ['grants' => $grants, 'deductions' => $deductions, 'player' => $playerId],
            );
            $this->refreshPeakAssets($playerId);
            $response = $this->ledger->record('ADMIN_ADJUSTMENT', $scope, $payload,
                ['balance' => $balance, 'version' => $wallet['version'] + 1],
                [Ledger::entry('wallet', $playerId, null, $delta, $balance), Ledger::entry('system', null, null, -$delta, null)],
                $now, 'account', $adminAccountId, $reason,
            );
            $this->audit->record('account', $adminAccountId, 'wallet.adjust', 'player', $playerId, [
                'before_balance' => $wallet['balance'], 'after_balance' => $balance,
                'transaction_id' => $response['transaction_id'], 'reason' => $reason,
            ], $operationId);
            return $response;
        });
    }

    public function wallet(string $playerId): array
    {
        $row = $this->store->one(
            'SELECT w.balance,w.version,
                (SELECT COALESCE(SUM(e.balance),0) FROM table_escrows e WHERE e.player_id=w.player_id) AS escrow_balance
             FROM wallets w WHERE w.player_id=:player',
            ['player' => $playerId],
        );
        if ($row === null) {
            throw new ApplicationError('RESOURCE_NOT_FOUND', 404);
        }
        return [
            'balance' => $row['balance'], 'version' => $row['version'],
            'escrow_balance' => $row['escrow_balance'], 'total_assets' => ChipAmount::add($row['balance'], $row['escrow_balance']),
        ];
    }

    public function statistics(string $playerId): array
    {
        $row = $this->statsRow($playerId);
        $categories = [];
        foreach ($this->store->all(
            'SELECT hand_category,hand_count FROM hand_type_stats WHERE player_id=:player ORDER BY hand_category',
            ['player' => $playerId],
        ) as $category) {
            $categories[$category['hand_category']] = $category['hand_count'];
        }
        return [
            ...$row,
            'win_rate' => $row['hands_played'] > 0 ? $row['hands_won'] / $row['hands_played'] : 0.0,
            'hand_types' => (object) $categories,
        ];
    }

    public function walletLedger(string $playerId, int $limit = 50, int $offset = 0): array
    {
        $this->wallet($playerId);
        return $this->ledgerList($playerId, null, null, null, $limit, $offset, selfOnly: true);
    }

    public function adminLedger(
        ?string $playerId = null,
        ?string $type = null,
        ?int $from = null,
        ?int $to = null,
        int $limit = 50,
        int $offset = 0,
    ): array {
        return $this->ledgerList($playerId, $type, $from, $to, $limit, $offset, selfOnly: false);
    }

    public function adminStatistics(?string $playerId = null, int $limit = 50, int $offset = 0): array
    {
        self::assertPagination($limit, $offset);
        $params = ['limit' => $limit, 'offset' => $offset];
        $filter = '';
        if ($playerId !== null) {
            $filter = ' WHERE s.player_id=:player';
            $params['player'] = $playerId;
        }
        $rows = $this->store->all(
            'SELECT s.player_id,p.display_name,p.kind FROM player_stats s JOIN players p ON p.id=s.player_id'
                . $filter . ' ORDER BY s.player_id LIMIT :limit OFFSET :offset',
            $params,
        );
        return array_map(fn (array $row): array => [...$row, ...$this->statistics($row['player_id'])], $rows);
    }

    /** @return array{wallet_total:int,escrow_total:int,issued_total:int,transaction_count:int} */
    public function verifyAccounting(): array
    {
        return $this->store->write(fn (): array => $this->ledger->verify());
    }

    /** @internal Used by the atomic hand settlement and recovery use cases. */
    public function escrow(string $roomId, string $playerId): array
    {
        return $this->store->one(
            'SELECT balance,version FROM table_escrows WHERE room_id=:room AND player_id=:player',
            ['room' => $roomId, 'player' => $playerId],
        ) ?? throw new ApplicationError('RESOURCE_NOT_FOUND', 404);
    }

    /** @internal Used by the atomic hand settlement use case. */
    public function refreshPeakAssets(string $playerId): void
    {
        $assets = $this->wallet($playerId)['total_assets'];
        $this->store->execute(
            'UPDATE player_stats SET peak_assets=:assets,version=version+1 WHERE player_id=:player AND peak_assets<:assets',
            ['assets' => $assets, 'player' => $playerId],
        );
    }

    private function moveToTable(
        string $type,
        string $roomId,
        string $playerId,
        ?int $seatNo,
        int $amount,
        string $operationId,
        int $expectedRoomVersion,
        int $now,
        bool $autoRebuy = false,
    ): array {
        self::checkAmount($amount);
        self::assertOperationId($operationId);
        return $this->store->write(function () use (
            $type, $roomId, $playerId, $seatNo, $amount, $operationId, $expectedRoomVersion, $now, $autoRebuy,
        ): array {
            $this->assertPermanentPlayer($playerId);
            $scope = [$roomId, $playerId, $operationId];
            $payload = $autoRebuy ? ['bot_rebuy', $expectedRoomVersion] : [$seatNo, $amount, $expectedRoomVersion];
            $previous = $this->ledger->replayTableMove($type, $scope, $payload);
            if ($previous !== null) {
                return $previous;
            }
            if (!$autoRebuy && $this->rebuyDecision($roomId, $playerId, $operationId) !== null) {
                throw new ApplicationError('IDEMPOTENCY_KEY_REUSED', 409);
            }
            $room = $this->mutableNormalRoom($roomId, $expectedRoomVersion);
            [$minimum, , $maximum, $seatLimit] = $this->buyInBounds($room);
            $wallet = $this->wallet($playerId);
            $this->ledger->assertBalance('wallet', $playerId, null, $wallet['balance']);
            if ($wallet['balance'] < $amount) {
                throw new ApplicationError('INSUFFICIENT_WALLET_BALANCE', 409);
            }
            if ($type === 'BUY_IN') {
                if ($amount < $minimum || $seatNo === null || $seatNo < 0) {
                    throw new ApplicationError('INVALID_BUY_IN', 422);
                }
                $occupied = $this->store->one(
                    "SELECT COUNT(*) AS count FROM room_seats WHERE room_id=:room AND status IN ('occupied','pending_leave')",
                    ['room' => $roomId],
                )['count'];
                if ($occupied >= $seatLimit) {
                    throw new ApplicationError('ROOM_STATE_CONFLICT', 409);
                }
                $this->occupySeat($roomId, $playerId, $seatNo, $now);
                $this->store->execute(
                    'INSERT INTO table_escrows(room_id,player_id,balance,updated_at) VALUES (:room,:player,0,:now)
                     ON CONFLICT(room_id,player_id) DO NOTHING',
                    ['room' => $roomId, 'player' => $playerId, 'now' => $now],
                );
            } else {
                $this->requireOccupiedSeat($roomId, $playerId);
            }
            $escrow = $this->escrow($roomId, $playerId);
            $this->ledger->assertBalance('escrow', $playerId, $roomId, $escrow['balance'], newZero: $type === 'BUY_IN');
            if ($type === 'BUY_IN' && $escrow['balance'] !== 0) {
                throw new InvariantViolation('A vacated seat unexpectedly has nonzero prior escrow.');
            }
            $escrowAfter = $escrow['balance'] + $amount;
            if ($escrowAfter < $minimum || $escrowAfter > $maximum) {
                throw new ApplicationError('INVALID_BUY_IN', 422);
            }
            $walletAfter = $wallet['balance'] - $amount;
            $this->updateWallet($playerId, $walletAfter, $wallet['version'], $now);
            $this->updateEscrow($roomId, $playerId, $escrowAfter, $escrow['version'], $now);
            $this->bumpRoomVersion($room);
            $this->refreshPeakAssets($playerId);
            $response = [
                'wallet_balance' => $walletAfter, 'escrow_balance' => $escrowAfter,
                'room_version' => $room['version'] + 1, 'amount' => $amount,
            ];
            if ($autoRebuy) {
                $response['outcome'] = RebuyOutcome::WalletBuyIn->value;
            }
            return $this->ledger->record($type, $scope, [$type, ...$payload], $response, [
                Ledger::entry('wallet', $playerId, null, -$amount, $walletAfter),
                Ledger::entry('escrow', $playerId, $roomId, $amount, $escrowAfter),
            ], $now, 'system');
        });
    }

    private function mutableNormalRoom(string $roomId, ?int $version = null, bool $allowClosed = false): array
    {
        $room = $this->store->one(
            'SELECT id,type,status,version,config_json FROM rooms WHERE id=:room',
            ['room' => $roomId],
        );
        if ($room === null) {
            throw new ApplicationError('RESOURCE_NOT_FOUND', 404);
        }
        if ($room['type'] !== 'normal' || $room['status'] === 'quarantined'
            || (!$allowClosed && $room['status'] === 'closed')) {
            throw new ApplicationError('ROOM_STATE_CONFLICT', 409);
        }
        if ($version !== null && $room['version'] !== $version) {
            throw new ApplicationError('VERSION_CONFLICT', 409, ['current_version' => $room['version']]);
        }
        if ($this->store->one("SELECT id FROM hands WHERE room_id=:room AND status='STARTED'", ['room' => $roomId]) !== null) {
            throw new ApplicationError('ROOM_STATE_CONFLICT', 409);
        }
        return $room;
    }

    private function occupySeat(string $roomId, string $playerId, int $seatNo, int $now): void
    {
        $occupied = $this->store->one(
            "SELECT room_id FROM room_seats WHERE status IN ('occupied','pending_leave')
             AND (player_id=:player OR (room_id=:room AND seat_no=:seat)) LIMIT 1",
            ['player' => $playerId, 'room' => $roomId, 'seat' => $seatNo],
        );
        if ($occupied !== null) {
            throw new ApplicationError('ROOM_STATE_CONFLICT', 409);
        }
        $this->store->execute(
            "INSERT INTO room_seats(room_id,seat_no,player_id,guest_id,status,updated_at)
             VALUES (:room,:seat,:player,NULL,'occupied',:now)
             ON CONFLICT(room_id,seat_no) DO UPDATE SET player_id=excluded.player_id,guest_id=NULL,status='occupied',
                 updated_at=excluded.updated_at WHERE room_seats.status='vacated'",
            ['room' => $roomId, 'seat' => $seatNo, 'player' => $playerId, 'now' => $now],
        );
    }

    private function requireOccupiedSeat(string $roomId, string $playerId, bool $allowPending = false): void
    {
        $row = $this->store->one(
            "SELECT status FROM room_seats WHERE room_id=:room AND player_id=:player
             AND status IN ('occupied','pending_leave')",
            ['room' => $roomId, 'player' => $playerId],
        );
        if ($row === null || (!$allowPending && $row['status'] !== 'occupied')) {
            throw new ApplicationError('ROOM_STATE_CONFLICT', 409);
        }
    }

    private function buyInBounds(array $room): array
    {
        $config = json_decode($room['config_json'], true, flags: JSON_THROW_ON_ERROR);
        $minimum = $config['min_buy_in'] ?? 2_000;
        $default = $config['default_buy_in'] ?? 10_000;
        $maximum = $config['max_buy_in'] ?? 10_000;
        $seatLimit = $config['max_seats'] ?? 6;
        if (!is_int($minimum) || !is_int($maximum) || !is_int($default) || !is_int($seatLimit)
            || $minimum <= 0 || $minimum > $default || $default > $maximum || $maximum > ChipAmount::MAXIMUM
            || $seatLimit < 2 || $seatLimit > 9) {
            throw new InvariantViolation('Stored buy-in configuration is invalid.');
        }
        return [$minimum, $default, $maximum, $seatLimit];
    }

    private function assertPermanentPlayer(string $id, bool $requireEnabled = true): array
    {
        $player = $this->store->one(
            'SELECT p.id,p.kind,p.enabled,a.status,a.must_change_password
             FROM players p LEFT JOIN accounts a ON a.id=p.account_id WHERE p.id=:id',
            ['id' => $id],
        );
        if ($player === null) {
            throw new ApplicationError('RESOURCE_NOT_FOUND', 404);
        }
        if ($requireEnabled && ($player['enabled'] !== 1 || ($player['kind'] === 'human'
            && ($player['status'] !== 'active' || $player['must_change_password'] !== 0)))) {
            throw new ApplicationError('FORBIDDEN', 403);
        }
        return $player;
    }

    private function assertSupplyChange(int $delta): void
    {
        $wallets = $this->store->one('SELECT COALESCE(SUM(balance),0) AS total FROM wallets')['total'];
        $escrows = $this->store->one('SELECT COALESCE(SUM(balance),0) AS total FROM table_escrows')['total'];
        $total = ChipAmount::add($wallets, $escrows);
        if ($total + $delta > ChipAmount::MAXIMUM || $total + $delta < 0) {
            throw new ApplicationError('VALIDATION_ERROR', 422);
        }
    }

    private function updateWallet(string $player, int $balance, int $version, int $now): void
    {
        $affected = $this->store->execute(
            'UPDATE wallets SET balance=:balance,version=version+1,updated_at=:now WHERE player_id=:player AND version=:version',
            compact('balance', 'now', 'player', 'version'),
        );
        if ($affected !== 1) {
            throw new ApplicationError('VERSION_CONFLICT', 409);
        }
    }

    private function updateEscrow(string $room, string $player, int $balance, int $version, int $now): void
    {
        $affected = $this->store->execute(
            'UPDATE table_escrows SET balance=:balance,version=version+1,updated_at=:now
             WHERE room_id=:room AND player_id=:player AND version=:version',
            compact('balance', 'now', 'room', 'player', 'version'),
        );
        if ($affected !== 1) {
            throw new ApplicationError('VERSION_CONFLICT', 409);
        }
    }

    private function bumpRoomVersion(array $room): void
    {
        if ($this->store->execute('UPDATE rooms SET version=version+1 WHERE id=:id AND version=:version',
            ['id' => $room['id'], 'version' => $room['version']]) !== 1) {
            throw new ApplicationError('VERSION_CONFLICT', 409);
        }
    }

    private function statsRow(string $playerId): array
    {
        return $this->store->one(
            'SELECT player_id,hands_played,hands_won,split_pot_hands,net_game_profit,max_win,max_loss,peak_assets,
                    admin_grants,admin_deductions,version FROM player_stats WHERE player_id=:player',
            ['player' => $playerId],
        ) ?? throw new ApplicationError('RESOURCE_NOT_FOUND', 404);
    }

    private function ledgerList(
        ?string $player,
        ?string $type,
        ?int $from,
        ?int $to,
        int $limit,
        int $offset,
        bool $selfOnly,
    ): array {
        self::assertPagination($limit, $offset);
        if ($from !== null && $to !== null && $from > $to) {
            throw new ApplicationError('VALIDATION_ERROR');
        }
        $params = compact('limit', 'offset');
        $conditions = [];
        if ($player !== null) {
            $params['player'] = $player;
            $conditions[] = 'EXISTS(SELECT 1 FROM ledger_entries e WHERE e.transaction_id=t.id AND e.player_id=:player)';
        }
        if ($type !== null) {
            $params['type'] = $type;
            $conditions[] = 't.business_type=:type';
        }
        if ($from !== null) {
            $params['from_time'] = $from;
            $conditions[] = 't.created_at>=:from_time';
        }
        if ($to !== null) {
            $params['to_time'] = $to;
            $conditions[] = 't.created_at<=:to_time';
        }
        $where = $conditions !== [] ? ' WHERE ' . implode(' AND ', $conditions) : '';
        $rows = $this->store->all(
            'SELECT t.id,t.business_type,t.reason,t.created_at FROM ledger_transactions t' . $where
            . ' ORDER BY t.created_at DESC,t.id DESC LIMIT :limit OFFSET :offset',
            $params,
        );
        $items = [];
        foreach ($rows as $row) {
            $entries = $this->store->all(
                'SELECT account_kind,player_id,room_id,delta,balance_after FROM ledger_entries WHERE transaction_id=:id'
                . ($selfOnly ? ' AND player_id=:player' : '') . ' ORDER BY id',
                $selfOnly ? ['id' => $row['id'], 'player' => $player] : ['id' => $row['id']],
            );
            $items[] = [
                'id' => $row['id'], 'type' => $row['business_type'],
                'reason' => $row['reason'], 'created_at' => gmdate('Y-m-d\TH:i:s\Z', $row['created_at']),
                'entries' => $entries,
            ];
        }
        return $items;
    }

    private static function assertOperationId(string $id): void
    {
        if ($id === '' || strlen($id) > 200 || preg_match('/[\x00-\x1F\x7F]/', $id) === 1) {
            throw new ApplicationError('VALIDATION_ERROR');
        }
    }

    private static function checkAmount(int $amount, bool $allowZero = false): void
    {
        if ($amount < ($allowZero ? 0 : 1) || $amount > ChipAmount::MAXIMUM) {
            throw new ApplicationError('VALIDATION_ERROR');
        }
    }

    private static function assertPagination(int $limit, int $offset): void
    {
        if ($limit < 1 || $limit > 100 || $offset < 0) {
            throw new ApplicationError('VALIDATION_ERROR');
        }
    }
}
