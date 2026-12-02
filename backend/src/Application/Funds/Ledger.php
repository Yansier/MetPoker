<?php

declare(strict_types=1);

namespace MetPoker\Application\Funds;

use MetPoker\Application\ApplicationError;
use MetPoker\Application\Persistence\Ids;
use MetPoker\Application\Persistence\Store;
use MetPoker\Domain\Poker\Chip\ChipAmount;
use MetPoker\Domain\Poker\Exception\InvariantViolation;

/** Internal writer and auditor for the formal ledger. Call the writer inside the enclosing funds transaction. */
final class Ledger
{
    public function __construct(private readonly Store $store, private readonly Ids $ids)
    {
    }

    public function replay(string $type, array $scope, array $payload): ?array
    {
        $previous = $this->find($type, $scope);
        return $previous === null ? null : self::replayReceipt($previous, $type, $payload);
    }

    /** Both keys reserve the same table-move scope under the caller's write transaction. */
    public function replayTableMove(string $type, array $scope, array $payload): ?array
    {
        $previous = $this->find($type, $scope);
        if ($previous !== null) {
            // Some v3 databases may have both types. Preserve each exact historical receipt.
            return self::replayReceipt($previous, $type, [$type, ...$payload], $payload);
        }
        $otherType = match ($type) {
            'BUY_IN' => 'TOP_UP',
            'TOP_UP' => 'BUY_IN',
        };
        if ($this->find($otherType, $scope) !== null) {
            throw new ApplicationError('IDEMPOTENCY_KEY_REUSED', 409);
        }
        return null;
    }

    private function find(string $type, array $scope): ?array
    {
        return $this->store->one(
            'SELECT business_type, fingerprint, response_json FROM ledger_transactions WHERE business_key = :key',
            ['key' => self::key($type, $scope)],
        );
    }

    private static function replayReceipt(array $previous, string $type, array $payload, ?array $legacyPayload = null): array
    {
        if ($previous['business_type'] !== $type || (!hash_equals($previous['fingerprint'], self::hash($payload))
            && ($legacyPayload === null || !hash_equals($previous['fingerprint'], self::hash($legacyPayload))))) {
            throw new ApplicationError('IDEMPOTENCY_KEY_REUSED', 409);
        }
        return json_decode($previous['response_json'], true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * @param list<array{kind:string,player:?string,room:?string,delta:int,balance:?int}> $entries
     * @return array<string, mixed>
     */
    public function record(
        string $type,
        array $scope,
        array $payload,
        array $response,
        array $entries,
        int $now,
        string $actorKind,
        ?string $actorAccountId = null,
        ?string $reason = null,
        ?string $transactionId = null,
    ): array {
        self::assertBalanced(array_column($entries, 'delta'));
        if (count($entries) < 2) {
            throw new InvariantViolation('A transaction must record both sides of the transfer.');
        }
        $id = $transactionId ?? $this->ids->newId('txn');
        $response['transaction_id'] = $id;
        $this->store->execute(
            'INSERT INTO ledger_transactions
                (id, business_type, business_key, fingerprint, actor_kind, actor_account_id, reason, response_json, created_at)
             VALUES (:id, :type, :key, :fingerprint, :actor, :account, :reason, :response, :created)',
            [
                'id' => $id, 'type' => $type, 'key' => self::key($type, $scope), 'fingerprint' => self::hash($payload),
                'actor' => $actorKind, 'account' => $actorAccountId, 'reason' => $reason,
                'response' => self::json($response), 'created' => $now,
            ],
        );
        foreach ($entries as $entry) {
            $this->store->execute(
                'INSERT INTO ledger_entries(transaction_id, account_kind, player_id, room_id, delta, balance_after)
                 VALUES (:transaction, :kind, :player, :room, :delta, :balance)',
                ['transaction' => $id, ...$entry],
            );
        }
        return $response;
    }

    public static function entry(string $kind, ?string $player, ?string $room, int $delta, ?int $balance): array
    {
        return compact('kind', 'player', 'room', 'delta', 'balance');
    }

    public function assertBalance(string $kind, string $player, ?string $room, int $balance, bool $newZero = false): void
    {
        $previous = $this->store->one(
            'SELECT balance_after FROM ledger_entries WHERE account_kind=:kind AND player_id=:player AND room_id IS :room
             ORDER BY id DESC LIMIT 1',
            compact('kind', 'player', 'room'),
        );
        if ($previous === null ? !$newZero || $balance !== 0 : $previous['balance_after'] !== $balance) {
            throw new InvariantViolation('Persisted balance does not match its last ledger entry.');
        }
    }

    /** @return array{wallet_total:int,escrow_total:int,issued_total:int,transaction_count:int} */
    public function verify(): array
    {
        $entries = $this->store->all(
            'SELECT e.id, e.transaction_id, e.account_kind, e.player_id, e.room_id, e.delta, e.balance_after, t.business_type
               FROM ledger_entries e JOIN ledger_transactions t ON t.id = e.transaction_id ORDER BY e.id',
        );
        $balances = [];
        $transactionDeltas = [];
        $systemEntries = [];
        $initialized = [];
        $issued = 0;
        foreach ($entries as $entry) {
            $transaction = $entry['transaction_id'];
            $transactionDeltas[$transaction][] = $entry['delta'];
            $kind = $entry['account_kind'];
            if ($kind === 'system') {
                if (!in_array($entry['business_type'], ['INITIAL_GRANT', 'ADMIN_ADJUSTMENT'], true)
                    || isset($systemEntries[$transaction])) {
                    throw new InvariantViolation('Ledger contains an unexpected system counterpart.');
                }
                $systemEntries[$transaction] = true;
                $issued = ChipAmount::add($issued, -$entry['delta']);
                continue;
            }
            $key = self::accountKey($kind, $entry['player_id'], $entry['room_id']);
            $expected = ChipAmount::add($balances[$key] ?? 0, $entry['delta']);
            if ($expected !== $entry['balance_after']) {
                throw new InvariantViolation('Ledger balance chain does not match a recorded balance.');
            }
            $balances[$key] = $expected;
            if ($entry['business_type'] === 'INITIAL_GRANT') {
                if ($kind !== 'wallet' || isset($initialized[$entry['player_id']])) {
                    throw new InvariantViolation('A player has a duplicate or invalid initial grant.');
                }
                $initialized[$entry['player_id']] = true;
            }
        }

        $transactions = $this->store->all('SELECT id, business_type FROM ledger_transactions');
        foreach ($transactions as $transaction) {
            $deltas = $transactionDeltas[$transaction['id']] ?? [];
            $system = in_array($transaction['business_type'], ['INITIAL_GRANT', 'ADMIN_ADJUSTMENT'], true);
            if (count($deltas) < 2 || $system !== isset($systemEntries[$transaction['id']])) {
                throw new InvariantViolation('A financial transaction lacks its expected counterparts.');
            }
            self::assertBalanced($deltas);
        }
        $walletTotal = 0;
        foreach ($this->store->all('SELECT player_id, balance FROM wallets') as $wallet) {
            if (!isset($initialized[$wallet['player_id']])) {
                throw new InvariantViolation('A wallet has no initial grant.');
            }
            $key = self::accountKey('wallet', $wallet['player_id'], null);
            if (($balances[$key] ?? null) !== $wallet['balance']) {
                throw new InvariantViolation('Wallet balance differs from the ledger.');
            }
            unset($balances[$key]);
            $walletTotal = ChipAmount::add($walletTotal, $wallet['balance']);
        }
        $escrowTotal = 0;
        foreach ($this->store->all('SELECT room_id, player_id, balance FROM table_escrows') as $escrow) {
            $key = self::accountKey('escrow', $escrow['player_id'], $escrow['room_id']);
            if (($balances[$key] ?? null) !== $escrow['balance']) {
                throw new InvariantViolation('Escrow balance differs from the ledger.');
            }
            unset($balances[$key]);
            $escrowTotal = ChipAmount::add($escrowTotal, $escrow['balance']);
        }
        if ($balances !== [] || ChipAmount::add($walletTotal, $escrowTotal) !== $issued) {
            throw new InvariantViolation('Formal asset total differs from issued chips.');
        }
        $this->verifyHandBarriers();
        return [
            'wallet_total' => $walletTotal, 'escrow_total' => $escrowTotal,
            'issued_total' => $issued, 'transaction_count' => count($transactions),
        ];
    }

    private function verifyHandBarriers(): void
    {
        if ($this->store->one(
            "SELECT h.id FROM hands h LEFT JOIN hand_settlements s ON s.hand_id=h.id
             LEFT JOIN hand_checkpoints c ON c.hand_id=h.id
             WHERE c.hand_id IS NULL OR ((h.status='SETTLED')<>(s.hand_id IS NOT NULL)) LIMIT 1",
        ) !== null || $this->store->one(
            "SELECT t.id FROM ledger_transactions t LEFT JOIN hand_settlements s ON s.transaction_id=t.id
             WHERE (t.business_type='HAND_SETTLEMENT')<>(s.hand_id IS NOT NULL) LIMIT 1",
        ) !== null) {
            throw new InvariantViolation('Formal hand, ledger and settlement barrier disagree.');
        }
        if ($this->store->one(
            "SELECT s.hand_id FROM hand_settlements s
             WHERE s.opening_total<>(SELECT COALESCE(SUM(opening_stack),0) FROM hand_participants p WHERE p.hand_id=s.hand_id)
                OR s.final_total<>(SELECT COALESCE(SUM(final_stack),0) FROM hand_participants p WHERE p.hand_id=s.hand_id)
                OR EXISTS(SELECT 1 FROM hand_participants p WHERE p.hand_id=s.hand_id AND (p.final_stack IS NULL OR
                   p.pot_awarded<>(SELECT COALESCE(SUM(amount),0) FROM pot_awards a WHERE a.hand_id=s.hand_id AND a.player_id=p.player_id)))
                OR EXISTS(SELECT 1 FROM pots p WHERE p.hand_id=s.hand_id AND
                   p.amount<>(SELECT COALESCE(SUM(amount),0) FROM pot_awards a WHERE a.hand_id=p.hand_id AND a.pot_no=p.pot_no))
             LIMIT 1",
        ) !== null) {
            throw new InvariantViolation('Formal settlement does not balance against participant and pot records.');
        }
        if ($this->store->one(
            "SELECT h.id FROM hands h JOIN hand_participants p ON p.hand_id=h.id
             LEFT JOIN table_escrows e ON e.room_id=h.room_id AND e.player_id=p.player_id
             WHERE (h.status='STARTED' AND (e.balance IS NOT p.opening_stack OR p.final_stack IS NOT NULL))
                OR (h.status='VOIDED' AND p.final_stack IS NOT NULL)
             LIMIT 1",
        ) !== null || $this->store->one(
            "SELECT h.id FROM hands h JOIN hand_settlements s ON s.hand_id=h.id
             JOIN hand_participants p ON p.hand_id=h.id
             WHERE (SELECT COUNT(*) FROM ledger_entries e WHERE e.transaction_id=s.transaction_id
                      AND e.account_kind='escrow' AND e.room_id=h.room_id AND e.player_id=p.player_id
                      AND e.delta=p.net_game_profit AND e.balance_after=p.final_stack)<>1
             LIMIT 1",
        ) !== null) {
            throw new InvariantViolation('Checkpoint or settlement escrow disagrees with the ledger.');
        }
    }

    private static function assertBalanced(array $deltas): void
    {
        $debits = $credits = 0;
        foreach ($deltas as $delta) {
            if (!is_int($delta)) {
                throw new InvariantViolation('Ledger must use integer deltas.');
            }
            if ($delta < 0) {
                $debits = ChipAmount::add($debits, -$delta);
            } else {
                $credits = ChipAmount::add($credits, $delta);
            }
        }
        if ($debits !== $credits) {
            throw new InvariantViolation('Ledger transaction is not balanced.');
        }
    }

    private static function key(string $type, array $scope): string
    {
        return self::hash([$type, ...$scope]);
    }

    private static function hash(array $payload): string
    {
        return hash('sha256', self::json($payload));
    }

    private static function accountKey(string $kind, string $player, ?string $room): string
    {
        return self::json([$kind, $player, $room]);
    }

    public static function json(array $payload): string
    {
        return json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
