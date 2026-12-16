<?php

declare(strict_types=1);

namespace MetPoker\Application\Realtime;

use Closure;
use MetPoker\Application\Admin\BotAdminService;
use MetPoker\Application\ApplicationError;
use MetPoker\Application\Bot\BotDecisionContextFactory;
use MetPoker\Application\Bot\BotDecisionRunner;
use MetPoker\Application\Funds\HandSettlementService;
use MetPoker\Application\Identity\Principal;
use MetPoker\Application\Persistence\Clock;
use MetPoker\Application\Persistence\Ids;
use MetPoker\Application\Persistence\Store;
use MetPoker\Domain\Bot\Contracts\BotStrategy;
use MetPoker\Domain\Bot\Profile\BotDifficulty;
use MetPoker\Domain\Bot\Profile\BotPersonality;
use MetPoker\Domain\Bot\Profile\BotProfile;
use MetPoker\Domain\Bot\Profile\BotStrategyParameters;
use MetPoker\Domain\Bot\Strategy\RuleBasedBotStrategy;
use MetPoker\Domain\Poker\Betting\ActionType;
use MetPoker\Domain\Poker\Betting\PlayerAction;
use MetPoker\Domain\Poker\Card\Deck;
use MetPoker\Domain\Poker\Chip\ChipAmount;
use MetPoker\Domain\Poker\Contracts\RandomSource;
use MetPoker\Domain\Poker\Exception\InvalidAction;
use MetPoker\Domain\Poker\Exception\InvariantViolation;
use MetPoker\Domain\Poker\Game\HandPhase;
use MetPoker\Domain\Poker\Game\PokerHand;
use MetPoker\Domain\Poker\Table\ButtonSelector;
use MetPoker\Domain\Poker\Table\Seat;

final class GameService
{
    /** @var array<string, LiveHand> */
    private array $hands = [];
    /** @var array<string, array{plan:PreparedCommand,settled:bool}> */
    private array $pendingActions = [];
    /** @var array<string, array{plan:PreparedCommand,version:int,attendees:array}> */
    private array $pendingStarts = [];
    /** @var array<string, array<string, SettledHandPresentation>> */
    private array $history = [];
    private int $peakHandEvents = 0;
    private int $peakSettledHands = 0;
    private readonly BotDecisionContextFactory $botContext;
    private readonly BotDecisionRunner $botRunner;
    private readonly BotStrategy $strategy;

    public function __construct(
        private readonly Store $store,
        private readonly RoomService $rooms,
        private readonly HandSettlementService $settlements,
        private readonly BotAdminService $bots,
        private readonly Clock $clock,
        private readonly Ids $ids,
        private readonly RandomSource $shuffleRandom,
        private readonly RandomSource $timerRandom,
        private readonly RandomSource $decisionRandom,
        private readonly RandomSource $samplingRandom,
        private readonly Closure $monotonicMs,
        ?BotStrategy $strategy = null,
    ) {
        $this->botContext = new BotDecisionContextFactory();
        $this->botRunner = new BotDecisionRunner();
        $this->strategy = $strategy ?? new RuleBasedBotStrategy();
    }

    public function hasActiveHand(string $roomId): bool
    {
        $live = $this->hands[$roomId] ?? null;
        return $live !== null && $live->hand->phase() !== HandPhase::Settled;
    }

    public function pendingSettlement(string $roomId): bool
    {
        return $this->pendingActions[$roomId]['settled'] ?? false;
    }

    public function hasPendingAction(string $roomId): bool
    {
        return isset($this->pendingActions[$roomId]);
    }

    public function forget(string $roomId): void
    {
        unset($this->hands[$roomId], $this->pendingActions[$roomId], $this->pendingStarts[$roomId], $this->history[$roomId]);
    }

    public function prepareDrain(string $roomId): ?PreparedCommand
    {
        $live = $this->hands[$roomId] ?? null;
        if ($live === null || !$this->hasActiveHand($roomId) || $live->finishing || isset($this->pendingActions[$roomId])) {
            return null;
        }
        $candidate = clone $live;
        $candidate->finishing = true;
        $candidate->manuallyPaused = false;
        $candidate->disconnectedPlayer = null;
        $candidate->disconnectExpiresMs = null;
        $candidate->deadlineMs = ($this->monotonicMs)();
        ++$candidate->generation;
        return $this->persistClock($roomId, $candidate);
    }

    /**
     * @param list<string> $connectedPlayerIds
     * @param (Closure():list<string>)|null $refreshConnected
     */
    public function prepareStart(string $roomId, array $connectedPlayerIds, ?Closure $refreshConnected = null): ?PreparedCommand
    {
        if ($this->hasActiveHand($roomId)) {
            return null;
        }
        if (($this->hands[$roomId] ?? null)?->waitingForNextHand(($this->monotonicMs)())) {
            return null;
        }
        $room = $this->rooms->room($roomId);
        $config = $room['config'];
        if (!in_array($room['status'], ['lobby', 'waiting', 'between_hands'], true)
            || ($room['closing_requested'] ?? false) || ($config['pause_next_hand'] ?? false)) {
            unset($this->pendingStarts[$roomId]);
            return null;
        }
        $eligible = $this->eligibleSeats($roomId, $connectedPlayerIds);
        if (count($eligible) < 2 || array_filter($eligible, static fn (array $seat): bool => $seat['kind'] !== 'bot') === []) {
            unset($this->pendingStarts[$roomId]);
            return null;
        }
        $pending = $this->pendingStarts[$roomId] ?? null;
        if ($pending !== null && $room['version'] === $pending['version'] && $eligible === $pending['attendees']) {
            return $pending['plan'];
        }
        unset($this->pendingStarts[$roomId]);

        $botSnapshots = $profiles = $seats = [];
        foreach ($eligible as $seat) {
            $id = $seat['player_id'];
            $seats[] = new Seat($id, $seat['seat_no'], $seat['stack']);
            if ($seat['kind'] !== 'bot') {
                continue;
            }
            $snapshot = $this->bots->snapshot($id);
            $botSnapshots[$id] = [
                'version' => $snapshot['version'], 'enabled' => $snapshot['enabled'], 'profile' => $snapshot['profile'],
            ];
            $profiles[$id] = self::profile($snapshot['profile']);
        }
        $numbers = array_column($eligible, 'seat_no');
        $old = $this->hands[$roomId] ?? null;
        $button = $old === null ? ButtonSelector::initial($numbers, $this->shuffleRandom)
            : ButtonSelector::next($old->hand->buttonSeat(), $numbers);
        $hand = PokerHand::start(
            $this->ids->newId('hand'), $seats, $button, $config['small_blind'], $config['big_blind'],
            Deck::shuffled($this->shuffleRandom),
        );
        $blindPlayers = [];
        foreach ($hand->publicEvents() as $event) {
            if ($event->type === 'blind_posted') {
                $blindPlayers[$event->payload['blind'] . '_player_id'] = $event->payload['player_id'];
            }
        }
        $candidate = new LiveHand($hand, $profiles, ($config['action_seconds'] ?? 30) * 1_000,
            ($config['disconnect_seconds'] ?? 120) * 1_000, $blindPlayers,
            $config['action_observation_ms'], $config['settlement_display_ms'],
            new HandPresentation(array_intersect_key(
                array_column($this->rooms->seats($roomId), 'display_name', 'player_id'), array_flip($hand->publicSeats()),
            )));
        $time = $this->clock->now();
        $terminal = $hand->phase() === HandPhase::Settled;
        $persistSettlement = $terminal && $room['type'] === 'normal'
            ? $this->settlements->prepareSettlement($roomId, $hand, self::settlementKey($hand), $time, advanceRoomVersion: false)
            : null;

        $reference = null;
        $plan = new PreparedCommand(
            function () use ($roomId, $room, $eligible, $connectedPlayerIds, $refreshConnected, $hand, $botSnapshots, $time, $terminal, $persistSettlement): array {
                $currentConnected = $refreshConnected === null ? $connectedPlayerIds : $refreshConnected();
                if ($this->rooms->room($roomId)['version'] !== $room['version']
                    || $this->eligibleSeats($roomId, $currentConnected) !== $eligible) {
                    throw new ApplicationError('VERSION_CONFLICT', 409);
                }
                if ($room['type'] === 'normal') {
                    $this->settlements->checkpoint($roomId, $hand, $time, $botSnapshots);
                    if ($persistSettlement !== null) {
                        $persistSettlement();
                    }
                } else {
                    foreach ($botSnapshots as $id => $expected) {
                        $current = $this->bots->snapshot((string) $id);
                        unset($current['player_id']);
                        if ($current !== $expected) {
                            throw new ApplicationError('VERSION_CONFLICT', 409);
                        }
                    }
                    if ($terminal) {
                        $this->settlePractice($roomId, $hand, $time);
                    } else {
                        $this->bump($roomId, 'active');
                    }
                }
                return $this->receipt($roomId, $hand);
            },
            function (array $result) use ($roomId, $candidate): void {
                unset($this->pendingStarts[$roomId]);
                $this->installHand($roomId, $candidate);
            },
            function () use ($roomId, $room, $eligible, &$reference): void {
                $plan = $reference?->get();
                if ($plan !== null) {
                    $this->pendingStarts[$roomId] = ['plan' => $plan, 'version' => $room['version'], 'attendees' => $eligible];
                }
            },
            function (\Throwable $error) use ($roomId): void {
                unset($this->pendingStarts[$roomId]);
            },
            kind: 'hand.start',
        );
        $reference = \WeakReference::create($plan);
        return $plan;
    }

    /** @param list<string> $connectedPlayerIds */
    public function prepareCommand(
        Principal $actor, string $type, string $roomId, array $payload, string $requestId, array $connectedPlayerIds,
    ): PreparedCommand {
        $live = $this->hands[$roomId] ?? null;
        if ($live === null || isset($this->pendingActions[$roomId])) {
            throw new ApplicationError('ROOM_STATE_CONFLICT', 409);
        }
        if ($actor->playerId === null || !in_array($actor->kind, ['authenticated', 'guest'], true)) {
            throw new ApplicationError('FORBIDDEN', 403);
        }
        $seats = $this->rooms->seats($roomId);
        $seat = null;
        foreach ($seats as $candidate) {
            if ($candidate['player_id'] === $actor->playerId && $candidate['kind'] !== 'bot') {
                $seat = $candidate;
                break;
            }
        }
        if ($seat === null) {
            throw new ApplicationError('FORBIDDEN', 403);
        }
        if ($type === 'room.pause' || $type === 'room.resume') {
            if ($type === 'room.pause' && ($this->rooms->room($roomId)['closing_requested'] ?? false)) {
                throw new ApplicationError('ROOM_STATE_CONFLICT', 409);
            }
            return $this->preparePause($roomId, $live, $seat, self::humanSeats($seats), $type === 'room.pause');
        }
        if ($type !== 'game.action' || !$this->hasActiveHand($roomId)) {
            throw new ApplicationError('ROOM_STATE_CONFLICT', 409);
        }
        if ($live->paused()) {
            throw new ApplicationError('ROOM_PAUSED', 409);
        }
        $hand = $live->hand;
        if (($payload['hand_id'] ?? null) !== $hand->handId()) {
            throw new ApplicationError('HAND_MISMATCH', 409);
        }
        $now = ($this->monotonicMs)();
        if (($payload['turn_id'] ?? null) !== $hand->turnId()
            || (array_key_exists('timer_generation', $payload) && $payload['timer_generation'] !== $live->generation)
            || $live->deadlineMs === null || $now >= $live->deadlineMs) {
            throw new ApplicationError('STALE_STATE', 409);
        }
        if ($hand->currentPlayerId() !== $actor->playerId) {
            throw new ApplicationError('NOT_YOUR_TURN', 409);
        }
        if ($live->observationRemaining($now) > 0) {
            throw new ApplicationError('TURN_NOT_OPEN', 409);
        }
        $action = is_string($payload['action'] ?? null) ? ActionType::tryFrom($payload['action']) : null;
        $target = $payload['target_round_total'] ?? null;
        if ($action === null || ($target !== null && (!is_int($target) || $target < 0 || $target > ChipAmount::MAXIMUM))) {
            throw new ApplicationError('VALIDATION_ERROR');
        }
        return $this->prepareAction($roomId, $live, new PlayerAction($hand->handId(), $hand->turnId(), $actor->playerId, $action, $target));
    }

    /**
     * @param list<string> $connectedPlayerIds
     * @param array<string, int>|null $disconnectDeadlines Deadlines recorded by the room authority at last disconnect.
     */
    public function connectionChanged(string $roomId, array $connectedPlayerIds, ?array $disconnectDeadlines = null): ?PreparedCommand
    {
        $live = $this->hands[$roomId] ?? null;
        if ($live === null || $live->finishing || isset($this->pendingActions[$roomId])) {
            return null;
        }
        $now = ($this->monotonicMs)();
        $settled = !$this->hasActiveHand($roomId);
        if ($settled && !$live->waitingForNextHand($now)) {
            return null;
        }
        $human = self::humanSeats($this->rooms->seats($roomId));
        $sole = count($human) === 1 ? $human[0] : null;
        $disconnected = null;
        $deadline = null;
        if ($sole !== null && $sole['status'] === 'occupied') {
            $player = $sole['player_id'];
            $deadline = $disconnectDeadlines === null ? $live->disconnectExpiresMs : ($disconnectDeadlines[$player] ?? null);
            if ($deadline !== null && $deadline <= $now) {
                return $this->finishDisconnected($roomId, $live, $player, $connectedPlayerIds, $now);
            }
            if (!in_array($player, $connectedPlayerIds, true)) {
                $disconnected = $player;
                $deadline ??= $now + $live->disconnectGraceMs;
            } else {
                $deadline = null;
            }
        }
        $closing = (bool) $this->rooms->room($roomId)['closing_requested'];
        $finish = ($sole !== null && $sole['status'] === 'pending_leave') || ($settled && ($human === [] || $closing));
        $releaseManual = $live->manuallyPaused && ($closing || $sole === null);
        if ($disconnected === $live->disconnectedPlayer && $deadline === $live->disconnectExpiresMs && !$finish && !$releaseManual) {
            return null;
        }
        $candidate = clone $live;
        $candidate->disconnectedPlayer = $disconnected;
        $candidate->disconnectExpiresMs = $deadline;
        if ($finish) {
            $candidate->finishing = true;
            $candidate->disconnectedPlayer = null;
            $candidate->disconnectExpiresMs = null;
        }
        if ($finish || $releaseManual) {
            $candidate->manuallyPaused = false;
        }
        $this->reclock($live, $candidate, $now);
        return $this->persistClock($roomId, $candidate);
    }

    /** @param list<string> $connectedPlayerIds */
    public function prepareTick(string $roomId, array $connectedPlayerIds): ?PreparedCommand
    {
        if (isset($this->pendingActions[$roomId])) {
            return $this->pendingActions[$roomId]['plan'];
        }
        $live = $this->hands[$roomId] ?? null;
        if ($live === null) {
            return null;
        }
        $now = ($this->monotonicMs)();
        $expired = $this->expireDisconnect($roomId, $live, $connectedPlayerIds, $now);
        if ($expired !== null) {
            return $expired;
        }
        if ($live->manuallyPaused && ($this->rooms->room($roomId)['closing_requested'] ?? false)) {
            return $this->connectionChanged($roomId, $connectedPlayerIds);
        }
        $task = $this->turnTask($roomId);
        return $task === null ? null : $this->prepareTurnTask($roomId, $task);
    }

    /** @return array{hand_id:string,turn_id:string,acting_player_id:string,timer_generation:int,deadline_ms:int}|null */
    public function turnTask(string $roomId): ?array
    {
        $live = $this->hands[$roomId] ?? null;
        return $live === null || $live->paused() || $live->deadlineMs === null ? null : [
            'hand_id' => $live->hand->handId(), 'turn_id' => $live->hand->turnId(),
            'acting_player_id' => $live->hand->currentPlayerId(), 'timer_generation' => $live->generation,
            'deadline_ms' => $live->deadlineMs,
        ];
    }

    /** A timer may enqueue only the task captured at scheduling time. */
    public function prepareTurnTask(string $roomId, array $task): ?PreparedCommand
    {
        if (isset($this->pendingActions[$roomId]) || $task !== $this->turnTask($roomId)
            || ($this->monotonicMs)() < $task['deadline_ms']) {
            return null;
        }
        $live = $this->hands[$roomId];
        $hand = $live->hand;
        $player = $task['acting_player_id'];
        $source = 'timeout';
        if (!$live->finishing && isset($live->botProfiles[$player])) {
            $context = $this->botContext->create($hand, $player, $live->botProfiles[$player], $this->decisionRandom, $this->samplingRandom);
            $decision = $this->botRunner->decide($this->strategy, $context);
            $action = $this->botRunner->toPlayerAction($hand, $decision->decision);
            $source = 'bot';
        } else {
            $action = new PlayerAction(
                $hand->handId(), $task['turn_id'], $player,
                $hand->legalActions()->allows(ActionType::Check) ? ActionType::Check : ActionType::Fold,
            );
            if ($live->finishing) {
                $source = 'safety';
            }
        }
        return $this->prepareAction($roomId, $live, $action, $source);
    }

    public function records(string $roomId, ?string $viewer): array
    {
        $hand = $this->hands[$roomId] ?? null;
        return [
            'hand_events' => $hand?->presentation->events() ?? [],
            'hand_names' => (object) ($hand?->presentation->names ?? []),
            'recent_hands' => array_values(array_map(static fn (SettledHandPresentation $item): array => $item->summary($viewer), $this->history[$roomId] ?? [])),
        ];
    }

    public function settlementPresentation(string $roomId, string $handId, ?string $viewer): array
    {
        $settled = $this->history[$roomId][$handId] ?? throw new ApplicationError('RESOURCE_NOT_FOUND', 404);
        return $settled->detail($viewer);
    }

    public function presentationPeaks(): array
    {
        return ['max_hand_events' => $this->peakHandEvents, 'max_recent_hands' => $this->peakSettledHands];
    }

    /** Caller supplies only the verified, currently seated viewer's player ID. */
    public function projection(string $roomId, ?string $viewerPlayerId): array
    {
        $live = $this->hands[$roomId] ?? null;
        if ($live === null) {
            return [];
        }
        $hand = $live->hand;
        $result = $hand->settlement();
        $players = [];
        $pot = 0;
        foreach ($hand->publicSeats() as $number => $id) {
            $state = $hand->playerState($id);
            if ($result === null) {
                $pot = ChipAmount::add($pot, $state['net_committed']);
            }
            $players[] = [
                'player_id' => $id, 'seat_no' => $number, 'stack' => $state['stack'], 'round_committed' => $state['round_committed'],
                'net_committed' => $state['net_committed'], 'folded' => $state['folded'], 'all_in' => $state['all_in'],
                'pot_awarded' => $state['pot_awarded'],
            ];
        }
        $awards = [];
        foreach ($result?->potAwards ?? [] as $award) {
            $awards[] = [
                'amount' => $award->pot->amount, 'eligible_player_ids' => $award->pot->eligiblePlayerIds,
                'awards' => (object) $award->amountsByPlayer,
            ];
        }
        $now = ($this->monotonicMs)();
        $observation = $live->observationRemaining($now);
        $remaining = $live->deadlineMs === null ? $live->remainingMs : max(0, $live->deadlineMs - $now);
        if ($remaining !== null && $hand->currentPlayerId() !== null && !isset($live->botProfiles[$hand->currentPlayerId()])) {
            $remaining = max(0, $remaining - $observation);
        }
        $view = [
            'hand_id' => $hand->handId(), 'phase' => $hand->phase()->value, 'button_seat' => $hand->buttonSeat(),
            ...$live->blindPlayers,
            'board' => $hand->boardCodes(), 'pot' => $pot, 'players' => $players, 'current_bet' => $hand->currentBet(),
            'turn_id' => $hand->turnId(), 'acting_player_id' => $hand->currentPlayerId(), 'timer_generation' => $live->generation,
            'duration_ms' => $live->durationMs, 'remaining_ms' => $remaining,
            'action_available_in_ms' => $observation, 'settlement_remaining_ms' => $live->displayRemaining($now),
            'deadline' => $live->deadlineUnixMs === null ? null : self::absoluteDeadline($live->deadlineUnixMs),
            'paused' => $live->paused(), 'pause_reasons' => array_values(array_filter([
                $live->manuallyPaused ? 'manual' : null, $live->disconnectedPlayer !== null ? 'disconnect' : null,
            ])),
            'public_revealed_cards' => (object) ($result?->revealedHoleCards ?? []),
            'end_reason' => $result?->endReason->value,
            'pot_awards' => $awards,
        ];
        if ($viewerPlayerId !== null && in_array($viewerPlayerId, $hand->publicSeats(), true)) {
            $view['hole_cards'] = [];
            foreach ($hand->eventsVisibleTo($viewerPlayerId) as $event) {
                if ($event->type === 'hole_card_dealt') {
                    $view['hole_cards'][] = $event->payload['card'];
                }
            }
            if ($viewerPlayerId === $hand->currentPlayerId() && !$live->paused()) {
                $legal = $hand->legalActions();
                $view['legal_actions'] = [
                    'types' => array_map(static fn (ActionType $type): string => $type->value, $legal->types),
                    'call_amount' => $legal->callAmount, 'actual_call_amount' => $legal->actualCallAmount,
                    'minimum_bet_target' => $legal->minimumBetTarget, 'minimum_raise_target' => $legal->minimumRaiseTarget,
                    'maximum_target' => $legal->maximumTarget, 'all_in_category' => $legal->allInCategory?->value,
                    'raise_reopened' => $legal->raiseReopened, 'has_responding_opponent' => $legal->hasRespondingOpponent,
                ];
            }
        }
        return $view;
    }

    private function prepareAction(string $roomId, LiveHand $live, PlayerAction $action, string $source = 'player'): PreparedCommand
    {
        $candidate = clone $live;
        $candidate->hand = clone $live->hand;
        try {
            $candidate->hand->act($action);
        } catch (InvalidAction $error) {
            throw new ApplicationError('ILLEGAL_ACTION', 422);
        }
        $time = $this->clock->now();
        $terminal = $candidate->hand->phase() === HandPhase::Settled;
        $type = $this->rooms->room($roomId)['type'];
        $persistSettlement = $terminal && $type === 'normal'
            ? $this->settlements->prepareSettlement($roomId, $candidate->hand, self::settlementKey($candidate->hand), $time)
            : null;
        $reference = null;
        $plan = new PreparedCommand(
            function () use ($roomId, $candidate, $time, $terminal, $persistSettlement, $action): array {
                if ($persistSettlement !== null) {
                    $persistSettlement();
                } elseif ($terminal) {
                    $this->settlePractice($roomId, $candidate->hand, $time);
                } else {
                    $this->bump($roomId);
                }
                return [...$this->receipt($roomId, $candidate->hand), 'accepted_turn_id' => $action->turnId];
            },
            function (array $result) use ($roomId, $candidate, $source): void {
                unset($this->pendingActions[$roomId]);
                $candidate->presentation = clone $candidate->presentation;
                $this->installHand($roomId, $candidate, $source);
            },
            $terminal || $source !== 'player' ? function () use ($roomId, $terminal, &$reference): void {
                $plan = $reference?->get();
                if ($plan !== null) {
                    $this->pendingActions[$roomId] = ['plan' => $plan, 'settled' => $terminal];
                }
            } : null,
            function (\Throwable $error) use ($roomId): void {
                unset($this->pendingActions[$roomId]);
            },
            kind: 'game.action',
        );
        $reference = \WeakReference::create($plan);
        return $plan;
    }

    private function expireDisconnect(string $roomId, LiveHand $live, array $connectedPlayerIds, int $now): ?PreparedCommand
    {
        if ($live->disconnectExpiresMs === null || $live->disconnectExpiresMs > $now || $live->disconnectedPlayer === null) {
            return null;
        }
        return $this->finishDisconnected($roomId, $live, $live->disconnectedPlayer, $connectedPlayerIds, $now);
    }

    private function finishDisconnected(string $roomId, LiveHand $live, string $player, array $connectedPlayerIds, int $now): PreparedCommand
    {
        $candidate = clone $live;
        $candidate->finishing = true;
        $candidate->manuallyPaused = false;
        $candidate->disconnectedPlayer = null;
        $candidate->disconnectExpiresMs = null;
        $this->reclock($live, $candidate, $now);
        return $this->persistClock($roomId, $candidate, $player, $connectedPlayerIds);
    }

    private function preparePause(string $roomId, LiveHand $live, array $seat, array $humanSeats, bool $pause): PreparedCommand
    {
        if (count($humanSeats) !== 1 || $seat['status'] !== 'occupied' || $live->finishing
            || ($live->hand->phase() === HandPhase::Settled && !$live->waitingForNextHand(($this->monotonicMs)()))) {
            throw new ApplicationError('FORBIDDEN', 403);
        }
        if ($pause === $live->manuallyPaused) {
            return new PreparedCommand(fn (): array => $this->receipt($roomId, $live->hand), static function (array $result): void {});
        }
        $candidate = clone $live;
        $candidate->manuallyPaused = $pause;
        $this->reclock($live, $candidate, ($this->monotonicMs)());
        return $this->persistClock($roomId, $candidate);
    }

    private function persistClock(string $roomId, LiveHand $candidate, ?string $expirePlayer = null, array $connectedPlayerIds = []): PreparedCommand
    {
        return new PreparedCommand(
            function () use ($roomId, $candidate, $expirePlayer, $connectedPlayerIds): array {
                $version = $this->rooms->room($roomId)['version'];
                if ($expirePlayer !== null) {
                    $this->rooms->expire($roomId, $expirePlayer, $connectedPlayerIds);
                }
                if ($this->rooms->room($roomId)['version'] === $version) {
                    $this->bump($roomId);
                }
                return [...$this->receipt($roomId, $candidate->hand), 'paused' => $candidate->paused()];
            },
            function (array $result) use ($roomId, $candidate): void {
                $this->hands[$roomId] = $candidate;
            },
        );
    }

    private function installHand(string $roomId, LiveHand $live, ?string $source = null): void
    {
        $live->presentation->capture($live->hand, $source ?? 'player');
        $this->peakHandEvents = max($this->peakHandEvents, count($live->presentation->events()));
        if ($live->hand->phase() === HandPhase::Settled) {
            $this->history[$roomId][$live->hand->handId()] = SettledHandPresentation::fromHand(
                $live->hand, $live->presentation->names, array_map('strval', array_keys($live->botProfiles)),
            );
            $this->history[$roomId] = array_slice($this->history[$roomId], -20, preserve_keys: true);
            $this->peakSettledHands = max($this->peakSettledHands, count($this->history[$roomId]));
        }
        $this->scheduleTurn($live, afterAction: $source !== null);
        $this->hands[$roomId] = $live;
    }

    private function scheduleTurn(LiveHand $live, bool $afterAction): void
    {
        ++$live->generation;
        $live->remainingMs = null;
        $live->observationUntilMs = $live->displayUntilMs = null;
        $live->observationRemainingMs = $live->displayRemainingMs = 0;
        $now = ($this->monotonicMs)();
        $observation = $afterAction && !$live->finishing ? $live->observationMs : 0;
        $live->observationUntilMs = $now + $observation;
        $player = $live->hand->currentPlayerId();
        if ($player === null) {
            $live->deadlineMs = null;
            $live->deadlineUnixMs = null;
            $live->durationMs = 0;
            if (!$live->finishing) {
                $live->displayUntilMs = $now + $live->settlementMs;
            }
            return;
        }
        $live->durationMs = match (true) {
            $live->finishing => 0,
            isset($live->botProfiles[$player]) => $this->timerRandom->nextInt(1_000, 3_000),
            default => $live->humanActionMs,
        };
        $delay = $observation + $live->durationMs;
        if (isset($live->botProfiles[$player])) {
            $live->durationMs = max($observation, $live->durationMs);
            $delay = $live->durationMs;
        }
        $live->deadlineMs = $now + $delay;
        $live->deadlineUnixMs = $this->clock->now() * 1_000 + $delay;
    }

    private function reclock(LiveHand $previous, LiveHand $candidate, int $now): void
    {
        if ($candidate->finishing) {
            $candidate->remainingMs = null;
            $candidate->deadlineMs = $candidate->hand->currentPlayerId() === null ? null : $now;
            $candidate->deadlineUnixMs = $candidate->deadlineMs === null ? null : $this->clock->now() * 1_000;
            $candidate->observationUntilMs = $candidate->displayUntilMs = null;
            $candidate->observationRemainingMs = $candidate->displayRemainingMs = 0;
        } elseif (!$previous->paused() && $candidate->paused()) {
            $candidate->remainingMs = $previous->deadlineMs === null ? null : max(0, $previous->deadlineMs - $now);
            $candidate->deadlineMs = null;
            $candidate->deadlineUnixMs = null;
            $candidate->observationRemainingMs = $previous->observationRemaining($now);
            $candidate->displayRemainingMs = $previous->displayRemaining($now);
            $candidate->observationUntilMs = $candidate->displayUntilMs = null;
        } elseif ($previous->paused() && !$candidate->paused()) {
            if ($previous->remainingMs !== null) {
                $candidate->deadlineMs = $now + $previous->remainingMs;
                $candidate->deadlineUnixMs = $this->clock->now() * 1_000 + $previous->remainingMs;
            }
            $candidate->remainingMs = null;
            $candidate->observationUntilMs = $now + $previous->observationRemainingMs;
            $candidate->displayUntilMs = $now + $previous->displayRemainingMs;
            $candidate->observationRemainingMs = $candidate->displayRemainingMs = 0;
        }
        ++$candidate->generation;
    }

    private function settlePractice(string $roomId, PokerHand $hand, int $now): void
    {
        $result = $hand->settlement() ?? throw new InvariantViolation('Practice settlement has no result.');
        foreach ($result->players as $participant) {
            if ($this->store->execute(
                'UPDATE practice_stacks SET balance=?,version=version+1,updated_at=? WHERE room_id=? AND participant_id=? AND balance=?',
                [$participant->finalStack, $now, $roomId, $participant->playerId, $participant->openingStack],
            ) !== 1) {
                throw new InvariantViolation('Practice opening stack changed before settlement.');
            }
        }
        $this->bump($roomId, 'between_hands');
    }

    private function bump(string $roomId, ?string $status = null): void
    {
        if ($this->store->execute('UPDATE rooms SET version=version+1,status=COALESCE(?,status) WHERE id=?', [$status, $roomId]) !== 1) {
            throw new ApplicationError('RESOURCE_NOT_FOUND', 404);
        }
    }

    private function receipt(string $roomId, PokerHand $hand): array
    {
        return [
            'room_id' => $roomId, 'state_version' => $this->rooms->room($roomId)['version'], 'hand_id' => $hand->handId(),
            'phase' => $hand->phase()->value, 'turn_id' => $hand->turnId(), 'settled' => $hand->phase() === HandPhase::Settled,
        ];
    }

    private function eligibleSeats(string $roomId, array $connectedPlayerIds): array
    {
        $seats = array_filter($this->rooms->seats($roomId), static fn (array $seat): bool =>
            $seat['status'] === 'occupied' && $seat['eligible'] && $seat['stack'] > 0
                && ($seat['kind'] === 'bot' || ($seat['ready'] && in_array($seat['player_id'], $connectedPlayerIds, true))));
        usort($seats, static fn (array $a, array $b): int => $a['seat_no'] <=> $b['seat_no']);
        return array_map(static fn (array $seat): array => [
            'seat_no' => $seat['seat_no'], 'player_id' => $seat['player_id'], 'kind' => $seat['kind'], 'stack' => $seat['stack'],
        ], $seats);
    }

    private static function humanSeats(array $seats): array
    {
        return array_values(array_filter($seats, static fn (array $seat): bool => $seat['kind'] !== 'bot'));
    }

    private static function settlementKey(PokerHand $hand): string
    {
        return 'settle:' . $hand->handId();
    }

    private static function absoluteDeadline(int $milliseconds): string
    {
        return gmdate('Y-m-d\TH:i:s', intdiv($milliseconds, 1_000)) . sprintf('.%03dZ', $milliseconds % 1_000);
    }

    private static function profile(array $data): BotProfile
    {
        $personality = BotPersonality::from($data['personality']);
        $difficulty = BotDifficulty::from($data['difficulty']);
        if (!isset($data['parameters'])) {
            return BotProfile::defaults($personality, $difficulty);
        }
        $p = $data['parameters'];
        return new BotProfile($personality, $difficulty, new BotStrategyParameters(
            $p['entry_threshold'], $p['call_threshold'], $p['aggression'], $p['raise_tendency'], $p['fold_pressure'],
            $p['value_bet'], $p['bluff'], $p['semi_bluff'], $p['pot_fraction'],
        ));
    }
}
