<?php

declare(strict_types=1);

namespace MetPoker\Tests\BotSimulation;

use LogicException;
use MetPoker\Application\Bot\BotDecisionContextFactory;
use MetPoker\Application\Bot\BotDecisionRunner;
use MetPoker\Domain\Bot\Context\BotDecisionContext;
use MetPoker\Domain\Bot\Context\BotPublicPlayer;
use MetPoker\Domain\Bot\Decision\BotDecision;
use MetPoker\Domain\Bot\Decision\InvalidBotDecision;
use MetPoker\Domain\Bot\Evaluation\PostflopEvaluator;
use MetPoker\Domain\Bot\Profile\BotDifficulty;
use MetPoker\Domain\Bot\Profile\BotPersonality;
use MetPoker\Domain\Bot\Profile\BotProfile;
use MetPoker\Domain\Bot\Strategy\RuleBasedBotStrategy;
use MetPoker\Domain\Poker\Betting\ActionType;
use MetPoker\Domain\Poker\Betting\PlayerAction;
use MetPoker\Domain\Poker\Card\Card;
use MetPoker\Domain\Poker\Card\Deck;
use MetPoker\Domain\Poker\Contracts\RandomSource;
use MetPoker\Domain\Poker\Exception\InvalidAction;
use MetPoker\Domain\Poker\Game\EndReason;
use MetPoker\Domain\Poker\Game\HandPhase;
use MetPoker\Domain\Poker\Game\PokerHand;
use MetPoker\Domain\Poker\Table\Seat;
use MetPoker\Tests\Support\HandDriver;
use MetPoker\Tests\Support\HandInspector;
use Random\Engine\Mt19937;
use Random\Randomizer;

/** Offline, synthetic hands and performance measurements for the built-in strategies. */
final class BotSimulation
{
    private const CONTEXT_FIELDS = [
        'handId', 'turnId', 'playerId', 'holeCards', 'board', 'phase', 'seatNumber', 'buttonSeat', 'smallBlind',
        'bigBlind', 'players', 'pot', 'currentBet', 'legal', 'profile', 'decisionRandom', 'samplingRandom',
        'aggressiveActionsThisRound',
    ];

    public function __construct(
        private readonly BotDecisionContextFactory $factory = new BotDecisionContextFactory(),
        private readonly BotDecisionRunner $runner = new BotDecisionRunner(),
        private readonly RuleBasedBotStrategy $strategy = new RuleBasedBotStrategy(),
    ) {
    }

    /** @return array<string, mixed> */
    public function play(int $hands, int $seed): array
    {
        if ($hands < 1 || $hands > 10_000) {
            throw new \InvalidArgumentException('Hand count must be between 1 and 10000.');
        }
        $started = hrtime(true);
        $tableRandom = self::random($seed, 'table');
        $deckRandom = self::random($seed, 'deal');
        $choiceRandom = self::random($seed, 'choice');
        $sampleRandom = self::random($seed, 'hypothetical');
        $profiles = [];
        $combinations = [];
        foreach (BotPersonality::cases() as $personality) {
            foreach (BotDifficulty::cases() as $difficulty) {
                $key = $personality->value . '/' . $difficulty->value;
                $profiles[$key] = BotProfile::defaults($personality, $difficulty);
                $combinations[$key] = new SimulationMetrics();
            }
        }
        $keys = array_keys($profiles);
        $sizes = array_fill_keys(range(2, 9), 0);
        $all = new SimulationMetrics();
        $byDifficulty = [];
        $byPersonality = [];
        $outcomes = [
            'distinct_blind_levels' => 0,
            'short_stack_hands' => 0,
            'mixed_personality_hands' => 0,
            'showdown_hands' => 0,
            'ordinary_showdown_hands' => 0,
            'uncontested_hands' => 0,
            'all_in_hands' => 0,
            'auto_runout_hands' => 0,
            'side_pot_hands' => 0,
            'multi_side_pot_hands' => 0,
            'tied_pot_hands' => 0,
            'illegal_commands_injected' => 0,
            'illegal_commands_rejected' => 0,
            'illegal_commands_accepted' => 0,
            'raw_invalid_strategy_decisions' => 0,
            'strategy_exception_fallbacks' => 0,
            'normal_fallbacks' => 0,
            'resolved_actions_rejected' => 0,
            'chip_drift' => 0,
            'repeated_cards' => 0,
            'repeat_awards' => 0,
            'non_termination' => 0,
            'hidden_information' => 0,
        ];
        $blindLevels = [];

        for ($number = 0; $number < $hands; ++$number) {
            $seatCount = 2 + $number % 8;
            ++$sizes[$seatCount];
            $bigBlind = [10, 20, 50, 100][$tableRandom->nextInt(0, 3)];
            $blindLevels[$bigBlind] = true;
            $seats = [];
            $keysByPlayer = [];
            $personalities = [];
            $shortStack = false;
            $seatNumber = $tableRandom->nextInt(1, 3);
            for ($index = 0; $index < $seatCount; ++$index) {
                $id = 'sim-' . ($index + 1);
                $stack = $this->startingStack($number, $index, $bigBlind, $tableRandom);
                $shortStack = $shortStack || $stack < 3 * $bigBlind;
                $seats[] = new Seat($id, $seatNumber, $stack);
                $seatNumber += $tableRandom->nextInt(2, 4);
                $key = $keys[($number * 5 + $index * 7) % count($keys)];
                $keysByPlayer[$id] = $key;
                $personality = $profiles[$key]->personality->value;
                $difficulty = $profiles[$key]->difficulty->value;
                $personalities[$personality] = true;
                $combinations[$key]->recordSeat();
                ($byDifficulty[$difficulty] ??= new SimulationMetrics())->recordSeat();
                ($byPersonality[$personality] ??= new SimulationMetrics())->recordSeat();
                $all->recordSeat();
            }
            $outcomes['short_stack_hands'] += (int) $shortStack;
            $outcomes['mixed_personality_hands'] += (int) (count($personalities) > 1);
            $button = $seats[$tableRandom->nextInt(0, $seatCount - 1)]->seatNumber;
            $hand = PokerHand::start('simulation-' . ($number + 1), $seats, $button, intdiv($bigBlind, 2), $bigBlind, Deck::shuffled($deckRandom));
            $preflopSeen = [];
            $actions = 0;
            $allIn = false;
            foreach ($seats as $seat) {
                $state = $hand->playerState($seat->playerId);
                $allIn = $allIn || $state['all_in'] || ($state['gross_committed'] >= $seat->stack);
            }
            while ($hand->phase() !== HandPhase::Settled) {
                if (++$actions > 500) {
                    $this->fail($outcomes, 'non_termination', $hand);
                }
                $current = $hand->currentPlayerId() ?? throw new LogicException('Expected an actor for a live hand.');
                $key = $keysByPlayer[$current];
                $profile = $profiles[$key];
                if ($actions === 1) {
                    $this->rejectInvalidCommand($hand, $outcomes, $seats);
                }
                [$context, $decision, $elapsed] = $this->decide($hand, $profile, $choiceRandom, $sampleRandom, $outcomes);
                $firstPreflop = $context->phase === HandPhase::Preflop && !isset($preflopSeen[$current]);
                if ($firstPreflop) {
                    $preflopSeen[$current] = true;
                }
                foreach ([$all, $combinations[$key], $byDifficulty[$profile->difficulty->value], $byPersonality[$profile->personality->value]] as $metrics) {
                    $metrics->record($context, $decision, $elapsed, $firstPreflop);
                }
                $state = $hand->playerState($current);
                $allIn = $allIn || $decision->type === ActionType::AllIn
                    || ($decision->type === ActionType::Call && $context->legal->actualCallAmount === $state['stack']);
                $this->act($hand, $decision, $outcomes);
                if ($hand->phase() !== HandPhase::Settled) {
                    foreach ($seats as $seat) {
                        $state = $hand->playerState($seat->playerId);
                        if ($state['stack'] < 0 || $state['stack'] + $state['net_committed'] !== $seat->stack) {
                            $this->fail($outcomes, 'chip_drift', $hand);
                        }
                    }
                }
            }
            $this->settlementAudit($hand, $seats, $outcomes);
            $outcomes['all_in_hands'] += (int) $allIn;
        }
        $outcomes['distinct_blind_levels'] = count($blindLevels);
        return [
            'seed' => $seed,
            'hands' => $hands,
            'seconds' => (hrtime(true) - $started) / 1_000_000_000,
            'table_size_hands' => $sizes,
            'outcomes' => $outcomes,
            'aggregate' => $all->report(),
            'by_personality' => self::metricReports($byPersonality),
            'by_difficulty' => self::metricReports($byDifficulty),
            'by_combination' => self::metricReports($combinations),
        ];
    }

    private function startingStack(int $number, int $seat, int $bigBlind, RandomSource $random): int
    {
        return match ($number % 6) {
            0 => $random->nextInt($bigBlind + 1, 3 * $bigBlind),
            1 => $seat % 3 === 0 ? $random->nextInt(1, 2 * $bigBlind) : $random->nextInt(12, 36) * $bigBlind,
            2 => $random->nextInt(8, 35) * $bigBlind + $random->nextInt(1, $bigBlind),
            3 => $random->nextInt(4, 9) * $bigBlind + $random->nextInt(1, $bigBlind),
            4 => $random->nextInt(40, 120) * $bigBlind,
            5 => $random->nextInt(2, 15) * $bigBlind + $random->nextInt(1, $bigBlind),
        };
    }

    /** @return array{BotDecisionContext, BotDecision, int} */
    private function decide(
        PokerHand $hand,
        BotProfile $profile,
        RandomSource $choice,
        RandomSource $samples,
        array &$outcomes,
    ): array {
        $actor = $hand->currentPlayerId() ?? throw new LogicException('A simulation decision must have a live actor.');
        $before = [$hand->turnId(), $hand->boardCodes(), $hand->remainingDeckCount(), count($hand->publicEvents())];
        $started = hrtime(true);
        $context = $this->factory->create($hand, $actor, $profile, $choice, $samples);
        $outcome = $this->runner->decide($this->strategy, $context);
        $elapsed = hrtime(true) - $started;
        if ($outcome->fallbackReason !== null) {
            ++$outcomes['normal_fallbacks'];
            $reason = $outcome->fallbackReason->value;
            $kind = str_contains($reason, 'exception') ? 'strategy_exception_fallbacks' : 'raw_invalid_strategy_decisions';
            $this->fail($outcomes, $kind, $hand);
        }
        if ($before !== [$hand->turnId(), $hand->boardCodes(), $hand->remainingDeckCount(), count($hand->publicEvents())]
            || !$this->matchesPublicAndOwnCards($context, $hand, $actor, $profile, $choice, $samples)) {
            $this->fail($outcomes, 'hidden_information', $hand);
        }
        return [$context, $outcome->decision, $elapsed];
    }

    private function matchesPublicAndOwnCards(
        BotDecisionContext $context,
        PokerHand $hand,
        string $actor,
        BotProfile $profile,
        RandomSource $choice,
        RandomSource $samples,
    ): bool {
        $expectedHole = $this->holeCards($hand, $actor);
        $hole = array_map(static fn (Card $card): string => $card->code(), $context->holeCards);
        $board = array_map(static fn (Card $card): string => $card->code(), $context->board);
        $publicSeats = $hand->publicSeats();
        $blinds = $hand->blinds();
        if (count(get_object_vars($context)) !== count(self::CONTEXT_FIELDS)
            || array_diff(array_keys(get_object_vars($context)), self::CONTEXT_FIELDS) !== []
            || $hole !== $expectedHole || count($expectedHole) !== 2 || $board !== $hand->boardCodes()
            || $context->handId !== $hand->handId() || $context->turnId !== $hand->turnId() || $context->playerId !== $actor
            || $context->phase !== $hand->phase() || $context->buttonSeat !== $hand->buttonSeat()
            || $context->smallBlind !== $blinds['small'] || $context->bigBlind !== $blinds['big']
            || $context->currentBet !== $hand->currentBet() || count($context->players) !== count($publicSeats)
            || $context->profile !== $profile || $context->decisionRandom !== $choice || $context->samplingRandom !== $samples) {
            return false;
        }
        $pot = 0;
        foreach ($context->players as $player) {
            if (!$player instanceof BotPublicPlayer || array_keys(get_object_vars($player)) !==
                ['playerId', 'seatNumber', 'stack', 'roundCommitted', 'netCommitted', 'folded', 'allIn']) {
                return false;
            }
            $state = $hand->playerState($player->playerId);
            if (($publicSeats[$player->seatNumber] ?? null) !== $player->playerId
                || [$player->stack, $player->roundCommitted, $player->netCommitted, $player->folded, $player->allIn] !==
                [$state['stack'], $state['round_committed'], $state['net_committed'], $state['folded'], $state['all_in']]) {
                return false;
            }
            $pot += $state['net_committed'];
        }
        return $context->pot === $pot;
    }

    /** @return list<string> */
    private function holeCards(PokerHand $hand, string $id): array
    {
        $cards = [];
        foreach ($hand->eventsVisibleTo($id) as $event) {
            if ($event->type === 'hole_card_dealt' && $event->privateForPlayerId === $id) {
                $cards[] = $event->payload['card'];
            }
        }
        return $cards;
    }

    /** @param list<Seat> $seats */
    private function rejectInvalidCommand(PokerHand $hand, array &$outcomes, array $seats): void
    {
        ++$outcomes['illegal_commands_injected'];
        $before = $this->fingerprint($hand, $seats);
        try {
            $actor = $hand->currentPlayerId() ?? throw new LogicException('Expected an actor for injection.');
            $turn = $hand->turnId() ?? throw new LogicException('Expected a live turn for injection.');
            $hand->act(new PlayerAction($hand->handId(), 'stale-' . $turn, $actor, $hand->legalActions()->types[0]));
        } catch (InvalidAction) {
            ++$outcomes['illegal_commands_rejected'];
            if ($before !== $this->fingerprint($hand, $seats)) {
                $this->fail($outcomes, 'illegal_commands_accepted', $hand);
            }
            return;
        }
        $this->fail($outcomes, 'illegal_commands_accepted', $hand);
    }

    /** @param list<Seat> $seats */
    private function fingerprint(PokerHand $hand, array $seats): array
    {
        return [
            $hand->currentPlayerId(), $hand->turnId(), $hand->phase(), $hand->boardCodes(),
            HandInspector::remainingCodes($hand), HandInspector::burnedCodes($hand),
            $hand->currentBet(), $hand->lastFullRaiseSize(), $hand->publicEvents(),
            array_map(static fn (Seat $seat): array => $hand->playerState($seat->playerId), $seats),
        ];
    }

    private function act(PokerHand $hand, BotDecision $decision, array &$outcomes): void
    {
        try {
            $hand->act($this->runner->toPlayerAction($hand, $decision));
        } catch (InvalidAction | InvalidBotDecision) {
            $this->fail($outcomes, 'resolved_actions_rejected', $hand);
        }
    }

    /** @param list<Seat> $seats */
    private function settlementAudit(PokerHand $hand, array $seats, array &$outcomes): void
    {
        $result = $hand->settlement() ?? throw new LogicException('Bot hand reached settlement without a result.');
        $cards = [...$hand->boardCodes(), ...HandInspector::remainingCodes($hand), ...HandInspector::burnedCodes($hand)];
        $opening = 0;
        foreach ($seats as $seat) {
            $cards = [...$cards, ...$this->holeCards($hand, $seat->playerId)];
            $opening += $seat->stack;
        }
        if (count($cards) !== 52 || count(array_unique($cards)) !== 52) {
            $this->fail($outcomes, 'repeated_cards', $hand);
        }
        $awards = [];
        $split = false;
        foreach ($result->potAwards as $pot) {
            $split = $split || count($pot->amountsByPlayer) > 1;
            if (array_sum($pot->amountsByPlayer) !== $pot->pot->amount) {
                $this->fail($outcomes, 'chip_drift', $hand);
            }
            foreach ($pot->amountsByPlayer as $id => $amount) {
                if ($result->players[$id]->folded || !in_array($id, $pot->pot->eligiblePlayerIds, true)) {
                    $this->fail($outcomes, 'chip_drift', $hand);
                }
                $awards[$id] = ($awards[$id] ?? 0) + $amount;
            }
        }
        foreach ($result->players as $row) {
            if ($row->finalStack < 0 || $row->netCommitted !== $row->grossCommitted - $row->uncalledReturned
                || $row->finalStack !== $row->openingStack - $row->netCommitted + $row->potAwarded
                || $row->potAwarded !== ($awards[$row->playerId] ?? 0)) {
                $this->fail($outcomes, 'chip_drift', $hand);
            }
        }
        if (array_sum(array_column($result->players, 'finalStack')) !== $opening
            || array_sum($awards) !== array_sum(array_column($result->players, 'netCommitted'))) {
            $this->fail($outcomes, 'chip_drift', $hand);
        }
        $events = array_column($hand->publicEvents(), 'type');
        $before = $this->fingerprint($hand, $seats);
        if (count(array_keys($events, 'hand_settled', true)) !== 1 || $result !== $hand->settlement()
            || $before !== $this->fingerprint($hand, $seats)) {
            $this->fail($outcomes, 'repeat_awards', $hand);
        }
        $allInReveal = array_search('all_in_cards_revealed', $events, true);
        $showdown = $result->endReason === EndReason::Showdown;
        $outcomes['showdown_hands'] += (int) $showdown;
        $outcomes['ordinary_showdown_hands'] += (int) ($showdown && $allInReveal === false);
        $outcomes['uncontested_hands'] += (int) ($result->endReason === EndReason::Uncontested);
        $outcomes['auto_runout_hands'] += (int) ($allInReveal !== false
            && in_array('board_dealt', array_slice($events, $allInReveal + 1), true));
        $outcomes['side_pot_hands'] += (int) (count($result->potAwards) > 1);
        $outcomes['multi_side_pot_hands'] += (int) (count($result->potAwards) > 2);
        $outcomes['tied_pot_hands'] += (int) $split;
    }

    /** @return never */
    private function fail(array &$outcomes, string $reason, PokerHand $hand): never
    {
        $outcomes[$reason] = ($outcomes[$reason] ?? 0) + 1;
        throw new LogicException(sprintf('%s in %s (count %d).', $reason, $hand->handId(), $outcomes[$reason]));
    }

    /**
     * Identical real engine fixtures and fresh identical random streams for each personality.
     *
     * @return array<string, mixed>
     */
    public function comparePersonalities(int $seed, int $casesPerSeed = 96): array
    {
        $metrics = [];
        $fixtureSeeds = [$seed, $seed + 1];
        $evaluator = new PostflopEvaluator();
        $started = hrtime(true);
        foreach ($fixtureSeeds as $fixtureSeed) {
            for ($case = 0; $case < $casesPerSeed; ++$case) {
                $phase = [HandPhase::Preflop, HandPhase::Flop, HandPhase::Turn, HandPhase::River][$case % 4];
                $size = [2, 3, 6, 9][intdiv($case, 4) % 4];
                $facingBet = intdiv($case, 16) % 3 === 2 && $phase !== HandPhase::Preflop;
                $bluffCandidate = null;
                foreach (BotPersonality::cases() as $personality) {
                    $tag = 'matched-' . $case;
                    $hand = $this->fixture($fixtureSeed, $tag, $size, $phase, $facingBet);
                    $profile = BotProfile::defaults($personality, BotDifficulty::Normal);
                    $failures = [];
                    [$context, $decision, $elapsed] = $this->decide(
                        $hand, $profile, self::random($fixtureSeed, $tag . '-choice'), self::random($fixtureSeed, $tag . '-samples'), $failures,
                    );
                    $bluffCandidate ??= $this->isBluffCandidate($context, $evaluator);
                    $this->act($hand, $decision, $failures);
                    $m = $metrics[$personality->value] ??= new SimulationMetrics();
                    $m->recordSeat();
                    $m->record($context, $decision, $elapsed, $phase === HandPhase::Preflop, $bluffCandidate);
                }
            }
        }
        $reports = self::metricReports($metrics);
        return [
            'seeds' => $fixtureSeeds,
            'cases_per_seed' => $casesPerSeed,
            'difficulty' => BotDifficulty::Normal->value,
            'seconds' => (hrtime(true) - $started) / 1_000_000_000,
            'by_personality' => $reports,
            'observations' => [
                'loose_aggressive_more_aggressive_than_loose_passive' => $reports['loose_aggressive']['aggression_rate_when_available']
                    > $reports['loose_passive']['aggression_rate_when_available'],
                'tight_passive_enters_less_than_loose_passive' => $reports['tight_passive']['entry_rate']
                    < $reports['loose_passive']['entry_rate'],
                'tight_aggressive_more_aggressive_postflop_than_tight_passive' => $reports['tight_aggressive']['postflop_aggression_rate_when_available']
                    > $reports['tight_passive']['postflop_aggression_rate_when_available'],
                'bluffer_uses_more_likely_bluff_spots_than_tight_passive' => $reports['bluffer']['bluff_rate_in_clear_candidates']
                    > $reports['tight_passive']['bluff_rate_in_clear_candidates'],
            ],
        ];
    }

    private function isBluffCandidate(BotDecisionContext $context, PostflopEvaluator $evaluator): bool
    {
        if ($context->phase === HandPhase::Preflop || !$context->legal->allows(ActionType::Bet)) {
            return false;
        }
        $assessment = $evaluator->evaluate($context);
        return $assessment->strength < 0.40 && !$assessment->flushDraw && !$assessment->openEnded && !$assessment->gutshot;
    }

    /** @return array<string, array<string, array<string, mixed>>> */
    public function benchmark(int $seed, int $repeats = 24): array
    {
        $scenarios = [
            'heads_up_preflop' => [2, HandPhase::Preflop],
            'heads_up_flop' => [2, HandPhase::Flop],
            'six_player_flop' => [6, HandPhase::Flop],
            'nine_player_flop' => [9, HandPhase::Flop],
            'nine_player_river' => [9, HandPhase::River],
        ];
        $results = [];
        foreach ($scenarios as $label => [$size, $phase]) {
            foreach (BotDifficulty::cases() as $difficulty) {
                $profile = BotProfile::defaults(BotPersonality::Balanced, $difficulty);
                $durations = [];
                $sampleCount = 0;
                for ($i = 0; $i < $repeats; ++$i) {
                    $tag = $label . '-' . $i;
                    $hand = $this->fixture($seed, $tag, $size, $phase, false);
                    $failures = [];
                    [, $decision, $elapsed] = $this->decide(
                        $hand, $profile, self::random($seed, $tag . '-choice'), self::random($seed, $tag . '-samples'), $failures,
                    );
                    $this->act($hand, $decision, $failures);
                    $durations[] = $elapsed;
                    $sampleCount += $decision->sampleCount;
                }
                $results[$label][$difficulty->value] = [
                    'decisions' => count($durations),
                    'monte_carlo_samples' => $sampleCount,
                    'decision_latency_ms' => SimulationMetrics::latency($durations),
                ];
            }
        }
        return $results;
    }

    private function fixture(int $seed, string $tag, int $size, HandPhase $phase, bool $facingBet): PokerHand
    {
        $seats = [];
        for ($index = 0; $index < $size; ++$index) {
            $seats[] = new Seat('fixture-' . ($index + 1), 2 + $index * 3, 2_000);
        }
        $fixtureRandom = self::random($seed, $tag . '-table');
        $button = $seats[$fixtureRandom->nextInt(0, $size - 1)]->seatNumber;
        $hand = PokerHand::start($tag, $seats, $button, 10, 20, Deck::shuffled(self::random($seed, $tag . '-deck')));
        while ($hand->phase() !== $phase) {
            $passive = $hand->legalActions()->allows(ActionType::Call) ? ActionType::Call : ActionType::Check;
            HandDriver::act($hand, $passive);
        }
        if ($facingBet) {
            $bet = intdiv(20 * $size, 2);
            HandDriver::act($hand, ActionType::Bet, max(20, $bet));
        }
        return $hand;
    }

    /**
     * Each independently derived deterministic stream is strictly test-only.
     */
    private static function random(int $seed, string $stream): RandomSource
    {
        $derived = (int) hexdec(substr(hash('sha256', $seed . ':' . $stream), 0, 8));
        return new class (new Randomizer(new Mt19937($derived))) implements RandomSource {
            public function __construct(private readonly Randomizer $randomizer)
            {
            }

            public function nextInt(int $minimum, int $maximum): int
            {
                return $this->randomizer->getInt($minimum, $maximum);
            }
        };
    }

    /** @param array<string, SimulationMetrics> $metrics */
    private static function metricReports(array $metrics): array
    {
        return array_map(static fn (SimulationMetrics $item): array => $item->report(), $metrics);
    }
}
