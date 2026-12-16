<?php

declare(strict_types=1);

namespace MetPoker\Application\Funds;

use MetPoker\Application\ApplicationError;
use MetPoker\Application\Persistence\Store;

/** The caller binds $playerId to the authenticated player. Roles cannot widen the participant query. */
final class HistoryService
{
    public function __construct(private readonly Store $store, private readonly HoleCardsCipher $cipher)
    {
    }

    /** @return array{items:list<array>, next_cursor:?string} */
    public function listHands(string $playerId, int $limit = 25, ?string $cursor = null): array
    {
        if ($limit < 1 || $limit > 100 || ($cursor !== null && (strlen($cursor) > 200 || $cursor === ''))) {
            throw new ApplicationError('VALIDATION_ERROR');
        }
        $conditions = '';
        $parameters = ['player' => $playerId, 'limit' => $limit + 1];
        if ($cursor !== null) {
            $anchor = $this->ownHand($playerId, $cursor);
            if ($anchor === null) {
                throw new ApplicationError('VALIDATION_ERROR');
            }
            $conditions = ' AND (h.started_at < :anchor_time OR (h.started_at = :anchor_time AND h.id < :anchor_id))';
            $parameters['anchor_time'] = $anchor['started_at'];
            $parameters['anchor_id'] = $anchor['id'];
        }
        $rows = $this->store->all(self::ownSelect()
            . $conditions . ' ORDER BY h.started_at DESC,h.id DESC LIMIT :limit', $parameters);
        $hasMore = count($rows) > $limit;
        $page = array_slice($rows, 0, $limit);
        return [
            'items' => array_map(self::summary(...), $page),
            'next_cursor' => $hasMore ? $page[count($page) - 1]['id'] : null,
        ];
    }

    public function handDetail(string $playerId, string $handId): ?array
    {
        $hand = $this->ownHand($playerId, $handId);
        if ($hand === null) {
            return null;
        }
        $public = [];
        foreach ($this->store->all(
            'SELECT player_id,cards_json FROM public_revealed_cards WHERE hand_id=:hand ORDER BY player_id',
            ['hand' => $handId],
        ) as $row) {
            $public[$row['player_id']] = self::decode($row['cards_json']);
        }
        $private = $this->store->one(
            'SELECT key_id,nonce,ciphertext FROM private_hole_cards_encrypted WHERE hand_id=:hand AND player_id=:player',
            ['hand' => $handId, 'player' => $playerId],
        ) ?? throw new ApplicationError('PRIVATE_HISTORY_UNAVAILABLE', 503);
        $potAwards = [];
        foreach ($this->store->all(
            'SELECT pot_no,player_id,amount FROM pot_awards WHERE hand_id=:hand ORDER BY pot_no,player_id',
            ['hand' => $handId],
        ) as $award) {
            $potAwards[$award['pot_no']][] = ['player_id' => $award['player_id'], 'amount' => $award['amount']];
        }
        $pots = [];
        foreach ($this->store->all(
            'SELECT pot_no,amount,eligible_player_ids_json,raw_layers_json FROM pots WHERE hand_id=:hand ORDER BY pot_no',
            ['hand' => $handId],
        ) as $pot) {
            $pots[] = [
                'pot_no' => $pot['pot_no'], 'amount' => $pot['amount'],
                'eligible_player_ids' => self::decode($pot['eligible_player_ids_json']),
                'raw_layers' => self::decode($pot['raw_layers_json']),
                'awards' => $potAwards[$pot['pot_no']] ?? [],
            ];
        }
        $participants = [];
        foreach ($this->store->all(
            'SELECT player_id,seat_no,opening_stack,gross_committed,uncalled_returned,net_committed,pot_awarded,
                    final_stack,net_game_profit,folded
             FROM hand_participants WHERE hand_id=:hand ORDER BY seat_no',
            ['hand' => $handId],
        ) as $row) {
            $row['folded'] = $row['folded'] === 1;
            $participants[] = $row;
        }
        return [
            ...self::summary($hand),
            'button_seat' => $hand['button_seat'],
            'board' => self::decode($hand['board_json']),
            'public_events' => self::decode($hand['public_events_json'], associative: false),
            'public_revealed_cards' => (object) $public,
            'my_private_hole_cards' => $this->cipher->decrypt(
                $handId, $playerId, $private['key_id'], $private['nonce'], $private['ciphertext'],
            ),
            'participants' => $participants,
            'pots' => $pots,
        ];
    }

    private static function ownSelect(): string
    {
        return "SELECT h.id,h.room_id,h.started_at,h.completed_at,h.end_reason,h.button_seat,
                       h.board_json,h.public_events_json,hp.opening_stack,hp.final_stack,hp.net_game_profit,hp.pot_awarded,hp.net_committed
                FROM hands h JOIN hand_participants hp ON hp.hand_id=h.id
                             JOIN players p ON p.id=hp.player_id
                WHERE hp.player_id=:player AND p.kind='human' AND h.type='normal' AND h.status='SETTLED'";
    }

    private function ownHand(string $player, string $hand): ?array
    {
        return $this->store->one(self::ownSelect() . ' AND h.id=:hand', compact('player', 'hand'));
    }

    private static function summary(array $row): array
    {
        return [
            'hand_id' => $row['id'], 'room_id' => $row['room_id'],
            'started_at' => gmdate('Y-m-d\TH:i:s\Z', $row['started_at']),
            'settled_at' => gmdate('Y-m-d\TH:i:s\Z', $row['completed_at']),
            'end_reason' => $row['end_reason'],
            'opening_stack' => $row['opening_stack'], 'final_stack' => $row['final_stack'],
            'net_game_profit' => $row['net_game_profit'], 'pot_awarded' => $row['pot_awarded'],
            'net_committed' => $row['net_committed'],
        ];
    }

    private static function decode(string $payload, bool $associative = true): mixed
    {
        return json_decode($payload, $associative, flags: JSON_THROW_ON_ERROR);
    }
}
