<?php

declare(strict_types=1);

namespace MetPoker\Application\Realtime;

use MetPoker\Domain\Poker\Card\Card;
use MetPoker\Domain\Poker\Game\PokerHand;
use MetPoker\Domain\Poker\HandEvaluation\HandEvaluator;

/** Value snapshot of a committed result. Neither the hand nor its deck survives in this record. */
final readonly class SettledHandPresentation
{
    private function __construct(
        private array $public,
        private array $personalByPlayer,
    ) {
    }

    public static function fromHand(PokerHand $hand, array $names, array $botIds): self
    {
        $result = $hand->settlement() ?? throw new \LogicException('Presentation requires a committed settlement.');
        $winners = $personal = [];
        foreach ($result->players as $player) {
            $id = $player->playerId;
            if ($player->potAwarded > 0) {
                $winners[] = [
                    'player_id' => $id, 'name' => $names[$id] ?? $id, 'amount' => $player->potAwarded,
                    'revealed_cards' => $result->revealedHoleCards[$id] ?? [],
                ];
            }
            if (!in_array($id, $botIds, true)) {
                $cards = [];
                foreach ($hand->eventsVisibleTo($id) as $event) {
                    if ($event->type === 'hole_card_dealt') {
                        $cards[] = $event->payload['card'];
                    }
                }
                $personal[$id] = [
                    'player_id' => $id, 'folded' => $player->folded, 'hole_cards' => $cards,
                    'gross_committed' => $player->grossCommitted, 'uncalled_returned' => $player->uncalledReturned,
                    'net_committed' => $player->netCommitted, 'pot_awarded' => $player->potAwarded,
                    'net_game_profit' => $player->netGameProfit,
                ];
            }
        }
        $pots = [];
        foreach ($result->potAwards as $no => $award) {
            $payouts = [];
            foreach ($award->amountsByPlayer as $id => $amount) {
                $payouts[] = ['player_id' => (string) $id, 'name' => $names[$id] ?? (string) $id, 'amount' => $amount];
            }
            $pots[] = ['pot_no' => $no, 'amount' => $award->pot->amount, 'payouts' => $payouts];
        }
        return new self([
            'hand_id' => $result->handId, 'status' => 'settled', 'reason' => $result->endReason->value,
            'board' => $result->board, 'winners' => $winners, 'pots' => $pots, 'total_pot' => array_sum(array_column($pots, 'amount')),
        ], $personal);
    }

    public function summary(?string $viewer): array
    {
        $own = $this->personalByPlayer[$viewer ?? ''] ?? null;
        $awards = array_map(static fn (array $winner): array => ['name' => $winner['name'], 'amount' => $winner['amount']], $this->public['winners']);
        return [
            'hand_id' => $this->public['hand_id'], 'status' => 'settled', 'reason' => $this->public['reason'], 'awards' => $awards,
            ...($own === null ? [] : ['personal' => ['net_game_profit' => $own['net_game_profit'], 'pot_awarded' => $own['pot_awarded']]]),
        ];
    }

    public function detail(?string $viewer): array
    {
        $detail = $this->public;
        $evaluator = new HandEvaluator();
        foreach ($detail['winners'] as &$winner) {
            $winner['hand_rank'] = $this->rank($evaluator, $winner['revealed_cards']);
        }
        unset($winner);
        $own = $this->personalByPlayer[$viewer ?? ''] ?? null;
        if ($own !== null) {
            $detail['personal'] = [...$own, 'hand_rank' => $this->rank($evaluator, $own['hole_cards']),
                'rank_basis' => $own['folded'] ? 'folded_reference' : ($detail['reason'] === 'showdown' ? 'showdown' : 'uncontested_reference')];
        }
        return $detail;
    }

    private function rank(HandEvaluator $evaluator, array $knownHoleCards): ?array
    {
        $known = [...$this->public['board'], ...$knownHoleCards];
        if (count($knownHoleCards) !== 2 || count($known) < 5) {
            return null;
        }
        $rank = $evaluator->evaluate(array_map(Card::fromString(...), $known));
        return ['category' => $rank->category->name, 'royal_flush' => $rank->isRoyalFlush(),
            'tiebreak' => $rank->tieBreak, 'best_five' => $rank->cardCodes()];
    }
}
