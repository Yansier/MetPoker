<?php

declare(strict_types=1);

namespace MetPoker\Tests\Unit;

use MetPoker\Application\Bot\BotDecisionContextFactory;
use MetPoker\Application\Bot\BotDecisionRunner;
use MetPoker\Application\Bot\BotFallbackReason;
use MetPoker\Domain\Bot\Context\BotDecisionContext;
use MetPoker\Domain\Bot\Contracts\BotStrategy;
use MetPoker\Domain\Bot\Decision\BotDecision;
use MetPoker\Domain\Bot\Decision\InvalidBotDecision;
use MetPoker\Domain\Bot\Profile\BotDifficulty;
use MetPoker\Domain\Bot\Profile\BotPersonality;
use MetPoker\Domain\Bot\Profile\BotProfile;
use MetPoker\Domain\Bot\Strategy\RuleBasedBotStrategy;
use MetPoker\Domain\Poker\Betting\ActionType;
use MetPoker\Domain\Poker\Betting\AllInCategory;
use MetPoker\Domain\Poker\Exception\InvariantViolation;
use MetPoker\Domain\Poker\Game\HandPhase;
use MetPoker\Domain\Poker\Game\PokerHand;
use MetPoker\Domain\Poker\Table\Seat;
use MetPoker\Tests\Support\DeckFactory;
use MetPoker\Tests\Support\HandDriver;
use MetPoker\Tests\Support\SeededRandomSource;
use PHPUnit\Framework\TestCase;

final class BotActionTest extends TestCase
{
    public function testOrdinaryCallAndFreeBigBlindCheckUseEngineAsAuthority(): void
    {
        $hand = $this->hand([1_000, 1_000]);
        $first = $this->context($hand);
        self::assertSame(50, $first->legal->actualCallAmount);
        $this->act($hand, ActionType::Call);
        self::assertSame(100, $hand->playerState('A')['round_committed']);
        $bigBlind = $this->context($hand);
        self::assertSame('B', $bigBlind->playerId);
        self::assertSame(0, $bigBlind->legal->actualCallAmount);
        self::assertSame(200, $bigBlind->legal->minimumRaiseTarget);
        $this->act($hand, ActionType::Check);
        self::assertSame(HandPhase::Flop, $hand->phase());
    }

    public function testShortCallAndNoResponderKeepMeaningfulCallOnly(): void
    {
        $short = $this->hand([55, 60]);
        $shortContext = $this->context($short);
        self::assertSame(5, $shortContext->legal->actualCallAmount);
        self::assertSame(AllInCategory::ShortCall, $shortContext->legal->allInCategory);
        $this->act($short, ActionType::AllIn);
        self::assertSame(55, $short->settlement()?->players['A']->netCommitted);

        $unmatched = $this->hand([80, 60]);
        $context = $this->context($unmatched);
        self::assertFalse($context->legal->hasRespondingOpponent);
        self::assertSame(10, $context->legal->actualCallAmount);
        $this->assertRejected($unmatched, BotDecision::forContext($context, ActionType::AllIn));
        $this->act($unmatched, ActionType::Call);
        self::assertSame(120, $unmatched->settlement()?->potAwards[0]->pot->amount);
    }

    public function testCompleteMinimumRaiseAndExclusiveAllInUpperBound(): void
    {
        $hand = $this->hand([1_000, 1_000]);
        $context = $this->context($hand);
        self::assertSame(200, $context->legal->minimumRaiseTarget);
        $this->assertRejected($hand, BotDecision::forContext($context, ActionType::Raise, 199));
        $this->assertRejected($hand, BotDecision::forContext($context, ActionType::Raise, 1_000));
        $this->assertRejected($hand, BotDecision::forContext($context, ActionType::Call, 100));
        $this->act($hand, ActionType::Raise, 200);
        self::assertSame(200, $hand->playerState('A')['round_committed']);

        $exact = $this->hand([200, 1_000]);
        $context = $this->context($exact);
        self::assertSame(200, $context->legal->maximumTarget);
        self::assertNull($context->legal->minimumRaiseTarget);
        self::assertSame(AllInCategory::FullRaise, $context->legal->allInCategory);
        $this->assertRejected($exact, BotDecision::forContext($context, ActionType::Raise, 200));
        $decision = BotDecision::forContext($context, ActionType::AllIn, 200);
        $action = (new BotDecisionRunner())->toPlayerAction($exact, $decision);
        self::assertNull($action->targetRoundTotal);
        $exact->act($action);
        self::assertTrue($exact->playerState('A')['all_in']);
    }

    public function testShortOpeningIsAllInInsteadOfAnOrdinaryBet(): void
    {
        $hand = $this->hand([150, 1_000]);
        HandDriver::act($hand, ActionType::Call);
        HandDriver::act($hand, ActionType::Check);
        HandDriver::act($hand, ActionType::Check);
        $context = $this->context($hand);
        self::assertSame(HandPhase::Flop, $context->phase);
        self::assertNull($context->legal->minimumBetTarget);
        self::assertSame(AllInCategory::ShortOpeningBet, $context->legal->allInCategory);
        $this->assertRejected($hand, BotDecision::forContext($context, ActionType::Bet, 50));
        $this->act($hand, ActionType::AllIn);
        self::assertSame(50, $hand->currentBet());
        self::assertTrue($hand->playerState('A')['all_in']);
    }

    public function testShortRaiseDoesNotReopenButCumulativeShortRaisesCan(): void
    {
        $closed = $this->hand([1_000, 180, 1_000]);
        HandDriver::act($closed, ActionType::Call);
        HandDriver::act($closed, ActionType::AllIn);
        HandDriver::act($closed, ActionType::Call);
        $context = $this->context($closed);
        self::assertSame(1, $context->aggressiveActionsThisRound);
        self::assertFalse($context->legal->raiseReopened);
        $this->assertRejected($closed, BotDecision::forContext($context, ActionType::Raise, 280));
        $this->assertRejected($closed, BotDecision::forContext($context, ActionType::AllIn));
        $this->act($closed, ActionType::Call);
        self::assertSame(180, $closed->playerState('A')['net_committed']);

        $open = $this->hand([150, 200, 1_000, 1_000, 1_000], 5);
        HandDriver::act($open, ActionType::Call);
        HandDriver::act($open, ActionType::Call);
        HandDriver::act($open, ActionType::Fold);
        HandDriver::act($open, ActionType::AllIn);
        HandDriver::act($open, ActionType::AllIn);
        $context = $this->context($open);
        self::assertSame('C', $context->playerId);
        self::assertSame(2, $context->aggressiveActionsThisRound);
        self::assertTrue($context->legal->raiseReopened);
        self::assertSame(300, $context->legal->minimumRaiseTarget);
        $this->act($open, ActionType::Raise, 300);
        self::assertSame(300, $open->playerState('C')['round_committed']);
    }

    public function testOldTurnForSameHandAndActorCannotBeApplied(): void
    {
        $hand = $this->hand([1_000, 1_000]);
        $firstContext = $this->context($hand);
        $decision = BotDecision::forContext($firstContext, ActionType::Call);
        HandDriver::act($hand, ActionType::Call);
        HandDriver::act($hand, ActionType::Check);
        HandDriver::act($hand, ActionType::Check);
        self::assertSame('A', $hand->currentPlayerId());
        self::assertNotSame($firstContext->turnId, $hand->turnId());
        $this->assertRejected($hand, $decision);
        $this->act($hand, ActionType::Check);
        self::assertSame(HandPhase::Turn, $hand->phase());
    }

    public function testStrategyExceptionFallsBackToCheckAndInvalidOutputFallsBackToFold(): void
    {
        $runner = new BotDecisionRunner();
        $free = $this->hand([1_000, 1_000]);
        HandDriver::act($free, ActionType::Call);
        $outcome = $runner->decide($this->strategy(static fn () => throw new \RuntimeException('injected failure')), $this->context($free));
        self::assertSame(BotFallbackReason::StrategyException, $outcome->fallbackReason);
        self::assertSame(ActionType::Check, $outcome->decision->type);
        $free->act($runner->toPlayerAction($free, $outcome->decision));
        self::assertSame(HandPhase::Flop, $free->phase());

        $facing = $this->hand([1_000, 1_000]);
        $outcome = $runner->decide($this->strategy(
            static fn (BotDecisionContext $context): BotDecision => BotDecision::forContext($context, ActionType::Raise, 199),
        ), $this->context($facing));
        self::assertSame(BotFallbackReason::InvalidDecision, $outcome->fallbackReason);
        self::assertSame(ActionType::Fold, $outcome->decision->type);
        $facing->act($runner->toPlayerAction($facing, $outcome->decision));
        self::assertSame(HandPhase::Settled, $facing->phase());
    }

    public function testPokerInvariantFailureIsNotConvertedToFallback(): void
    {
        $hand = $this->hand([1_000, 1_000]);
        $this->expectException(InvariantViolation::class);
        (new BotDecisionRunner())->decide(
            $this->strategy(static fn () => throw new InvariantViolation('injected invariant failure')),
            $this->context($hand),
        );
    }

    public function testStrategyInternalDecisionRejectionIsCountedAsInvalidOutput(): void
    {
        $hand = $this->hand([1_000, 1_000]);
        $runner = new BotDecisionRunner();
        $outcome = $runner->decide(
            $this->strategy(static fn () => throw new InvalidBotDecision('injected internal validation failure')),
            $this->context($hand),
        );
        self::assertSame(BotFallbackReason::InvalidDecision, $outcome->fallbackReason);
        self::assertSame(ActionType::Fold, $outcome->decision->type);
        $hand->act($runner->toPlayerAction($hand, $outcome->decision));
        self::assertSame(HandPhase::Settled, $hand->phase());
    }

    public function testDefaultStrategyCanPlayWeakAndStrongBoundaryHandsThroughEngine(): void
    {
        $runner = new BotDecisionRunner();
        $strategy = new RuleBasedBotStrategy();
        $plain = PokerHand::start('weak-facing', [new Seat('A', 1, 1_000), new Seat('B', 2, 1_000), new Seat('C', 3, 1_000)],
            1, 50, 100, DeckFactory::withTop(['7D', 'AC', 'KC', '2C', 'AD', 'KD']));
        HandDriver::act($plain, ActionType::Raise, 900);
        $outcome = $runner->decide($strategy, $this->context($plain));
        self::assertNull($outcome->fallbackReason);
        self::assertSame(ActionType::Fold, $outcome->decision->type);
        $plain->act($runner->toPlayerAction($plain, $outcome->decision));
        self::assertTrue($plain->playerState('B')['folded']);

        $strong = PokerHand::start('strong', [new Seat('A', 1, 55), new Seat('B', 2, 60)],
            1, 50, 100, DeckFactory::withTop(['2C', 'AS', '7D', 'AD']));
        $outcome = $runner->decide($strategy, $this->context($strong));
        self::assertNull($outcome->fallbackReason);
        self::assertContains($outcome->decision->type, [ActionType::Call, ActionType::AllIn]);
        $strong->act($runner->toPlayerAction($strong, $outcome->decision));
        self::assertSame(HandPhase::Settled, $strong->phase());
    }

    private function act(PokerHand $hand, ActionType $type, ?int $target = null): void
    {
        $runner = new BotDecisionRunner();
        $outcome = $runner->decide($this->strategy(
            static fn (BotDecisionContext $context): BotDecision => BotDecision::forContext($context, $type, $target),
        ), $this->context($hand));
        self::assertNull($outcome->fallbackReason);
        $hand->act($runner->toPlayerAction($hand, $outcome->decision));
    }

    private function assertRejected(PokerHand $hand, BotDecision $decision): void
    {
        $turn = $hand->turnId();
        try {
            (new BotDecisionRunner())->toPlayerAction($hand, $decision);
            self::fail('Invalid decision reached the poker engine.');
        } catch (InvalidBotDecision) {
            self::assertSame($turn, $hand->turnId());
        }
    }

    /** @param list<int> $stacks */
    private function hand(array $stacks, int $button = 1): PokerHand
    {
        $seats = [];
        foreach ($stacks as $index => $stack) {
            $seats[] = new Seat(chr(ord('A') + $index), $index + 1, $stack);
        }
        return PokerHand::start('actions', $seats, $button, 50, 100, DeckFactory::withTop([]));
    }

    private function context(PokerHand $hand): BotDecisionContext
    {
        $profile = BotProfile::defaults(BotPersonality::TightPassive, BotDifficulty::Hard);
        return (new BotDecisionContextFactory())->create(
            $hand, $hand->currentPlayerId(), $profile, new SeededRandomSource(2), new SeededRandomSource(3),
        );
    }

    private function strategy(\Closure $decision): BotStrategy
    {
        return new class ($decision) implements BotStrategy {
            public function __construct(private readonly \Closure $decision)
            {
            }

            public function decide(BotDecisionContext $context): BotDecision
            {
                return ($this->decision)($context);
            }
        };
    }
}
