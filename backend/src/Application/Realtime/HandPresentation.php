<?php

declare(strict_types=1);

namespace MetPoker\Application\Realtime;

use MetPoker\Domain\Poker\Game\PokerHand;
use MetPoker\Domain\Poker\Settlement\SettlementResult;

/** Bounded public events and a separately projected result for the authenticated participant. */
final class HandPresentation
{
    private const EVENT_LIMIT = 96;
    private int $cursor = 0;
    private int $sequence = 0;
    private string $phase = 'PREFLOP';
    private array $events = [];

    public function __construct(public readonly array $names)
    {
        $this->append('hand_started');
    }

    public function capture(PokerHand $hand, string $source): void
    {
        foreach ($hand->publicEvents($this->cursor) as $event) {
            $p = $event->payload;
            switch ($event->type) {
                case 'blind_posted':
                    $this->append('blind', ['player_id' => $p['player_id'], 'blind' => $p['blind'], 'amount' => $p['amount']]);
                    break;
                case 'player_acted':
                    $this->append('action', ['player_id' => $p['player_id'], 'phase' => $this->phase, 'action' => $p['action'],
                        'committed' => $p['committed'], 'round_total' => $p['round_total'], 'source' => $source,
                        ...($p['all_in_category'] === null ? [] : ['all_in_category' => $p['all_in_category']])]);
                    break;
                case 'board_dealt':
                    $this->phase = $p['phase'];
                    $this->append('board', ['phase' => $this->phase, 'cards' => $p['cards']]);
                    break;
                case 'uncalled_returned':
                    $this->append('return', ['player_id' => $p['player_id'], 'amount' => $p['amount']]);
                    break;
                case 'all_in_cards_revealed':
                    $this->append('reveal', ['cards_by_player' => (object) $p['players']]);
                    break;
                case 'hand_settled':
                    $this->captureSettlement($hand->settlement());
                    break;
            }
        }
        $this->cursor = $hand->eventCount();
    }

    public function events(): array
    {
        return $this->events;
    }

    private function captureSettlement(SettlementResult $result): void
    {
        // A pre-runout reveal already records every legally exposed all-in hand.
        $revealed = $result->revealedHoleCards;
        foreach ($this->events as $event) {
            if ($event['type'] === 'reveal') {
                $revealed = array_diff_key($revealed, (array) $event['cards_by_player']);
            }
        }
        if ($revealed !== []) {
            $this->append('reveal', ['cards_by_player' => (object) $revealed]);
        }
        foreach ($result->potAwards as $index => $award) {
            $this->append('award', ['pot_no' => $index, 'amount' => $award->pot->amount, 'awards' => (object) $award->amountsByPlayer]);
        }
        $this->append('settled', ['reason' => $result->endReason->value]);
    }

    private function append(string $type, array $fields = []): void
    {
        $this->events[] = ['seq' => ++$this->sequence, 'type' => $type, ...$fields];
        if (count($this->events) > self::EVENT_LIMIT) {
            array_shift($this->events);
        }
    }
}
