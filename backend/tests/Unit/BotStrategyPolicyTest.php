<?php

declare(strict_types=1);

namespace MetPoker\Tests\Unit;

use MetPoker\Application\Bot\BotDecisionContextFactory;
use MetPoker\Application\Bot\BotDecisionRunner;
use MetPoker\Domain\Bot\Evaluation\EquityEstimator;
use MetPoker\Domain\Bot\Evaluation\PostflopEvaluator;
use MetPoker\Domain\Bot\Profile\BotDifficulty;
use MetPoker\Domain\Bot\Profile\BotPersonality;
use MetPoker\Domain\Bot\Profile\BotProfile;
use MetPoker\Domain\Bot\Profile\BotStrategyParameters;
use MetPoker\Domain\Bot\Strategy\RuleBasedBotStrategy;
use MetPoker\Domain\Poker\Betting\ActionType;
use MetPoker\Domain\Poker\Betting\AllInCategory;
use MetPoker\Domain\Poker\Contracts\RandomSource;
use MetPoker\Domain\Poker\Game\EndReason;
use MetPoker\Domain\Poker\Game\HandPhase;
use MetPoker\Domain\Poker\Game\PokerHand;
use MetPoker\Domain\Poker\HandEvaluation\HandCategory;
use MetPoker\Domain\Poker\Table\Seat;
use MetPoker\Tests\Support\DeckFactory;
use MetPoker\Tests\Support\HandDriver;
use MetPoker\Tests\Support\SeededRandomSource;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class BotStrategyPolicyTest extends TestCase
{
    /** @return iterable<string, array{array, int, int, int, BotPersonality, BotDifficulty}> */
    public static function provableRiverCalls(): iterable
    {
        $privateRoyal = ['2C', 'AS', '3C', 'KS', '4C', 'QS', 'JS', 'TS', '5D', '7H', '6D', '8H'];
        $publicRoyal = ['2C', '3D', '4C', '5D', '6C', 'AS', 'KS', 'QS', '7D', 'JS', '8D', 'TS'];
        $publicQuads = ['2C', 'AS', '3C', '5D', '4C', '7S', '7H', '7D', '6D', '7C', '8D', '4D'];
        foreach ([
            'A-private-royal' => [$privateRoyal, [1_900], false],
            'B-public-royal' => [$publicRoyal, [100, 800, 1_900], true],
            'C-highest-kicker' => [$publicQuads, [100, 800], false],
        ] as $scenario => [$deck, $prices, $tie]) {
            foreach (BotDifficulty::cases() as $difficulty) {
                $personalities = $difficulty === BotDifficulty::Hard
                    ? BotPersonality::cases()
                    : [BotPersonality::TightPassive];
                foreach ($personalities as $personality) {
                    foreach ($prices as $price) {
                        yield "$scenario-{$price}-{$personality->value}-{$difficulty->value}" => [
                            $deck, $price, $tie ? 100 + $price : 200 + 2 * $price, 2, $personality, $difficulty,
                        ];
                    }
                }
            }
        }

        // Alternative button, suit and blocked kicker order. The opponent's second ace ties the quads.
        $publicRoyalHearts = ['2C', '3D', '4C', '5D', '6C', 'AH', 'KH', 'QH', '7D', 'JH', '8D', 'TH'];
        $sharedHighestKicker = ['AD', 'AH', '3C', '5D', '4C', '9D', '9H', '9S', '6D', '9C', '8D', '4D'];
        foreach (BotDifficulty::cases() as $difficulty) {
            yield "D-public-royal-hearts-{$difficulty->value}" => [
                $publicRoyalHearts, 800, 900, 14, BotPersonality::TightPassive, $difficulty,
            ];
            yield "E-quad-ace-tie-{$difficulty->value}" => [
                $sharedHighestKicker, 800, 900, 14, BotPersonality::TightPassive, $difficulty,
            ];
        }
    }

    #[DataProvider('provableRiverCalls')]
    public function testPositiveProvableRiverCallSettlesWithoutStrategyFallback(
        array $deck,
        int $price,
        int $award,
        int $button,
        BotPersonality $personality,
        BotDifficulty $difficulty,
    ): void {
        $hand = self::riverWithPrice($price, $deck, $button);
        $factory = new BotDecisionContextFactory();
        $runner = new BotDecisionRunner();
        $context = $factory->create(
            $hand,
            'hero',
            BotProfile::defaults($personality, $difficulty),
            new class implements RandomSource {
                public function nextInt(int $minimum, int $maximum): int { return $maximum; }
            },
            new SeededRandomSource(21_105),
        );
        self::assertSame(HandPhase::River, $context->phase);
        self::assertSame($price, $context->legal->actualCallAmount);
        self::assertSame(200 + 2 * $price, $context->contestablePotAfterCall());
        self::assertSame(
            $price === 1_900
                ? [ActionType::Fold, ActionType::Call, ActionType::AllIn]
                : [ActionType::Fold, ActionType::Call, ActionType::Raise, ActionType::AllIn],
            $context->legal->types,
        );
        self::assertSame($price !== 1_900, $context->legal->hasRespondingOpponent);

        $outcome = $runner->decide(new RuleBasedBotStrategy(), $context);
        self::assertNull($outcome->fallbackReason);
        self::assertContains(
            $outcome->decision->type,
            $price === 1_900 ? [ActionType::Call, ActionType::AllIn] : [ActionType::Call],
        );
        self::assertSame(0, $outcome->decision->sampleCount);
        $action = $runner->toPlayerAction($hand, $outcome->decision);
        self::assertNull($action->targetRoundTotal);
        $hand->act($action);
        $settlement = $hand->settlement();
        self::assertNotNull($settlement);
        self::assertSame(EndReason::Showdown, $settlement->endReason);
        self::assertSame($award, $settlement->players['hero']->potAwarded);
        self::assertSame(1_900 - $price + $award, $settlement->players['hero']->finalStack);
        self::assertSame(4_000 - $settlement->players['hero']->finalStack, $settlement->players['opponent']->finalStack);
    }

    public function testShortRiverCallExcludesUnmatchedOpponentExcessFromSplit(): void
    {
        $deck = ['2C', '3D', '4C', '5D', '6C', 'AS', 'KS', 'QS', '7D', 'JS', '8D', 'TS'];
        $hand = self::riverWithPrice(1_900, $deck, heroStack: 950);
        $context = (new BotDecisionContextFactory())->create(
            $hand,
            'hero',
            BotProfile::defaults(BotPersonality::TightPassive, BotDifficulty::Hard),
            new SeededRandomSource(19),
            new SeededRandomSource(31),
        );
        self::assertSame(1_900, $context->legal->callAmount);
        self::assertSame(850, $context->legal->actualCallAmount);
        self::assertSame(2_100, $context->pot);
        self::assertSame(1_900, $context->contestablePotAfterCall());
        self::assertSame(AllInCategory::ShortCall, $context->legal->allInCategory);
        self::assertFalse($context->legal->hasRespondingOpponent);

        $runner = new BotDecisionRunner();
        $outcome = $runner->decide(new RuleBasedBotStrategy(), $context);
        self::assertNull($outcome->fallbackReason);
        self::assertContains($outcome->decision->type, [ActionType::Call, ActionType::AllIn]);
        $action = $runner->toPlayerAction($hand, $outcome->decision);
        self::assertNull($action->targetRoundTotal);
        $hand->act($action);
        $result = $hand->settlement();
        self::assertNotNull($result);
        self::assertSame(EndReason::Showdown, $result->endReason);
        self::assertSame(1_050, $result->uncalledReturns['opponent']);
        self::assertSame(950, $result->players['hero']->potAwarded);
        self::assertSame(950, $result->players['hero']->finalStack);
        self::assertSame(2_000, $result->players['opponent']->finalStack);
    }

    public function testEasyCannotRandomlyDiscardProvableRoyalFlush(): void
    {
        $deck = ['2C', 'AS', '3C', 'KS', '4C', 'QS', 'JS', 'TS', '5D', '7H', '6D', '8H'];
        $hand = self::riverWithPrice(1_900, $deck);
        // A competing heuristic reaches 1.0, so Easy would otherwise flip this near-equal call to a fold.
        $profile = new BotProfile(
            BotPersonality::TightPassive,
            BotDifficulty::Easy,
            new BotStrategyParameters(0.5, 1.0, 0.0, 0.0, 1.0, 0.0, 0.0, 0.0, 0.5),
        );
        $context = (new BotDecisionContextFactory())->create(
            $hand,
            'hero',
            $profile,
            new class implements RandomSource {
                public function nextInt(int $minimum, int $maximum): int { return $minimum; }
            },
            new SeededRandomSource(31),
        );
        $runner = new BotDecisionRunner();
        $outcome = $runner->decide(new RuleBasedBotStrategy(), $context);
        self::assertNull($outcome->fallbackReason);
        self::assertContains($outcome->decision->type, [ActionType::Call, ActionType::AllIn]);
        $hand->act($runner->toPlayerAction($hand, $outcome->decision));
        self::assertSame(4_000, $hand->settlement()?->players['hero']->finalStack);
    }

    /** @return iterable<string, array{list<string>, HandCategory}> */
    public static function beatableRiverHands(): iterable
    {
        yield 'flush against higher flush' => [
            ['AH', '2H', 'KH', '6H', '9D', '4H', '8H', 'JH', '3D', '6D', 'TD', '7C'],
            HandCategory::Flush,
        ];
        yield 'straight against higher straight' => [
            ['KS', '8S', 'AD', '9D', '6C', 'TH', 'JS', 'QD', '7C', '2C', '3D', '4H'],
            HandCategory::Straight,
        ];
        yield 'quad kings kicker against ace kicker' => [
            ['AS', 'KS', '2C', '5D', '4C', '7S', '7H', '7D', '6D', '7C', '8D', '4D'],
            HandCategory::FourOfAKind,
        ];
    }

    #[DataProvider('beatableRiverHands')]
    public function testBeatableRiverHandMayFoldDespiteEveryTrialWinning(array $deck, HandCategory $category): void
    {
        $hand = self::riverWithPrice(1_900, $deck);
        $context = (new BotDecisionContextFactory())->create(
            $hand,
            'hero',
            BotProfile::defaults(BotPersonality::TightPassive, BotDifficulty::Hard),
            new SeededRandomSource(17),
            new class implements RandomSource {
                public function nextInt(int $minimum, int $maximum): int { return $minimum; }
            },
        );
        self::assertSame($category, (new PostflopEvaluator())->evaluate($context)->rank->category);
        $estimate = (new EquityEstimator())->estimate($context, 20);
        self::assertSame(20, $estimate->wins);
        self::assertSame(1.0, $estimate->equity);

        $runner = new BotDecisionRunner();
        $outcome = $runner->decide(new RuleBasedBotStrategy(), $context);
        self::assertNull($outcome->fallbackReason);
        self::assertSame(ActionType::Fold, $outcome->decision->type);
        self::assertSame(20, $outcome->decision->sampleCount);
        $hand->act($runner->toPlayerAction($hand, $outcome->decision));

        // Replay the same real hand and call to verify a legal counterexample reaches showdown.
        $witness = self::riverWithPrice(1_900, $deck);
        HandDriver::act($witness, ActionType::AllIn);
        $settlement = $witness->settlement();
        self::assertNotNull($settlement);
        self::assertSame(EndReason::Showdown, $settlement->endReason);
        self::assertSame(0, $settlement->players['hero']->potAwarded);
        self::assertSame(4_000, $settlement->players['opponent']->potAwarded);
    }

    public function testHardAvoidsExpensiveRiverCallThatEasyAccepts(): void
    {
        $factory = new BotDecisionContextFactory();
        $runner = new BotDecisionRunner();
        $strategy = new RuleBasedBotStrategy();
        $results = [];
        foreach (BotDifficulty::cases() as $difficulty) {
            foreach ([100, 800] as $price) {
                $hand = self::riverWithPrice($price);
                $context = $factory->create(
                    $hand,
                    'hero',
                    BotProfile::defaults(BotPersonality::LoosePassive, $difficulty),
                    new class implements RandomSource {
                        public function nextInt(int $minimum, int $maximum): int { return $maximum; }
                    },
                    new SeededRandomSource(21_105),
                );
                $outcome = $runner->decide($strategy, $context);
                self::assertNull($outcome->fallbackReason);
                self::assertSame($context->profile->tuning->equitySamples, $outcome->decision->sampleCount);
                $results[$difficulty->value][$price] = $outcome->decision->type;
                $hand->act($runner->toPlayerAction($hand, $outcome->decision));
                self::assertNotNull($hand->settlement());
            }
        }
        self::assertSame(ActionType::Call, $results['hard'][100]);
        self::assertSame(ActionType::Call, $results['easy'][800]);
        self::assertSame(ActionType::Fold, $results['hard'][800]);
    }

    /** @param list<string>|null $deckTop */
    public static function riverWithPrice(int $price, ?array $deckTop = null, int $button = 2, int $heroStack = 2_000): PokerHand
    {
        $deck = DeckFactory::withTop($deckTop ?? ['7S', '9H', '8H', 'TD', '3C', 'QS', '9C', '5D', '3D', '4C', '6D', '2H']);
        $hand = PokerHand::start(
            'river-price',
            [new Seat('hero', $button, $heroStack), new Seat('opponent', 9, 2_000)],
            $button,
            50,
            100,
            $deck,
        );
        HandDriver::act($hand, ActionType::Call);
        for ($n = 0; $n < 5; ++$n) {
            HandDriver::act($hand, ActionType::Check);
        }
        if ($price === 1_900) {
            HandDriver::act($hand, ActionType::AllIn);
        } else {
            HandDriver::act($hand, ActionType::Bet, $price);
        }
        return $hand;
    }
}
