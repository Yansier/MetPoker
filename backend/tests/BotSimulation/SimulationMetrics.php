<?php

declare(strict_types=1);

namespace MetPoker\Tests\BotSimulation;

use MetPoker\Domain\Bot\Context\BotDecisionContext;
use MetPoker\Domain\Bot\Decision\BotDecision;
use MetPoker\Domain\Poker\Betting\ActionType;
use MetPoker\Domain\Poker\Betting\AllInCategory;
use MetPoker\Domain\Poker\Game\HandPhase;

final class SimulationMetrics
{
    /** @var array<string, int|float> */
    private array $counts = [
        'seated_hands' => 0,
        'decisions' => 0,
        'first_preflop_decisions' => 0,
        'entries' => 0,
        'facing_call' => 0,
        'folds' => 0,
        'calls' => 0,
        'checks' => 0,
        'bets' => 0,
        'raises' => 0,
        'aggression_opportunities' => 0,
        'aggressive_decisions' => 0,
        'postflop_aggression_opportunities' => 0,
        'postflop_aggression' => 0,
        'bluffs' => 0,
        'semi_bluffs' => 0,
        'clear_bluff_candidates' => 0,
        'bluffs_on_clear_candidates' => 0,
        'all_in_actions' => 0,
        'monte_carlo_samples' => 0,
        'aggressive_increments_bb' => 0.0,
    ];

    /** @var list<int> */
    private array $durations = [];

    public function recordSeat(): void
    {
        ++$this->counts['seated_hands'];
    }

    public function record(
        BotDecisionContext $context,
        BotDecision $decision,
        int $durationNs,
        bool $firstPreflop = false,
        bool $clearBluffCandidate = false,
    ): void {
        $this->durations[] = $durationNs;
        ++$this->counts['decisions'];
        $this->counts['monte_carlo_samples'] += $decision->sampleCount;
        $canCall = $context->legal->actualCallAmount > 0;
        $allInCall = in_array($context->legal->allInCategory, [AllInCategory::ShortCall, AllInCategory::FullCall], true);
        $aggression = match ($decision->type) {
            ActionType::Bet, ActionType::Raise => true,
            ActionType::AllIn => !$allInCall,
            default => false,
        };
        $call = $decision->type === ActionType::Call || ($decision->type === ActionType::AllIn && $allInCall);
        $aggressionAvailable = $context->legal->allows(ActionType::Bet) || $context->legal->allows(ActionType::Raise)
            || ($context->legal->allows(ActionType::AllIn) && !$allInCall);
        $postflop = $context->phase !== HandPhase::Preflop;
        if ($firstPreflop) {
            ++$this->counts['first_preflop_decisions'];
            $this->counts['entries'] += (int) ($aggression || $call);
        }
        $this->counts['facing_call'] += (int) $canCall;
        $this->counts['folds'] += (int) ($decision->type === ActionType::Fold);
        $this->counts['calls'] += (int) $call;
        $this->counts['checks'] += (int) ($decision->type === ActionType::Check);
        $this->counts['bets'] += (int) ($decision->type === ActionType::Bet);
        $this->counts['raises'] += (int) ($decision->type === ActionType::Raise);
        $this->counts['aggression_opportunities'] += (int) $aggressionAvailable;
        $this->counts['aggressive_decisions'] += (int) $aggression;
        $this->counts['postflop_aggression_opportunities'] += (int) ($postflop && $aggressionAvailable);
        $this->counts['postflop_aggression'] += (int) ($postflop && $aggression);
        $this->counts['bluffs'] += (int) ($postflop && $aggression && $decision->intent === 'bluff');
        $this->counts['semi_bluffs'] += (int) ($postflop && $aggression && $decision->intent === 'semi_bluff');
        $this->counts['clear_bluff_candidates'] += (int) $clearBluffCandidate;
        $this->counts['bluffs_on_clear_candidates'] += (int) ($clearBluffCandidate && $aggression && $decision->intent === 'bluff');
        $this->counts['all_in_actions'] += (int) ($decision->type === ActionType::AllIn);
        if ($aggression) {
            $target = $decision->type === ActionType::AllIn ? $context->legal->maximumTarget : $decision->targetRoundTotal;
            $this->counts['aggressive_increments_bb'] += ($target - $context->currentBet) / $context->bigBlind;
        }
    }

    /** @return array<string, mixed> */
    public function report(): array
    {
        $counts = $this->counts;
        unset($counts['aggressive_increments_bb']);
        return [
            ...$counts,
            'entry_rate' => $this->ratio('entries', 'first_preflop_decisions'),
            'fold_rate_facing_call' => $this->ratio('folds', 'facing_call'),
            'call_rate_facing_call' => $this->ratio('calls', 'facing_call'),
            'aggression_rate_when_available' => $this->ratio('aggressive_decisions', 'aggression_opportunities'),
            'postflop_aggression_rate_when_available' => $this->ratio('postflop_aggression', 'postflop_aggression_opportunities'),
            'postflop_bluff_rate_when_available' => $this->ratio('bluffs', 'postflop_aggression_opportunities'),
            'postflop_semi_bluff_rate_when_available' => $this->ratio('semi_bluffs', 'postflop_aggression_opportunities'),
            'bluff_rate_in_clear_candidates' => $this->ratio('bluffs_on_clear_candidates', 'clear_bluff_candidates'),
            'all_in_rate_per_decision' => $this->ratio('all_in_actions', 'decisions'),
            'average_aggressive_increment_bb' => $this->ratio('aggressive_increments_bb', 'aggressive_decisions'),
            'decision_latency_ms' => self::latency($this->durations),
        ];
    }

    private function ratio(string $numerator, string $denominator): ?float
    {
        return $this->counts[$denominator] === 0 ? null : $this->counts[$numerator] / $this->counts[$denominator];
    }

    /**
     * @param list<int> $durationsNs
     * @return array{mean:float,p50:float,p95:float,p99:float,max:float}|null
     */
    public static function latency(array $durationsNs): ?array
    {
        $count = count($durationsNs);
        if ($count === 0) {
            return null;
        }
        sort($durationsNs, SORT_NUMERIC);
        $percentile = static fn (int $percent): float => $durationsNs[intdiv($count * $percent + 99, 100) - 1] / 1_000_000;
        return [
            'mean' => array_sum($durationsNs) / $count / 1_000_000,
            'p50' => $percentile(50),
            'p95' => $percentile(95),
            'p99' => $percentile(99),
            'max' => $durationsNs[$count - 1] / 1_000_000,
        ];
    }
}
