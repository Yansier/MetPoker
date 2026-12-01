<?php

declare(strict_types=1);

namespace MetPoker\Tests\Unit;

use MetPoker\Application\Bot\BotDecisionContextFactory;
use MetPoker\Application\Bot\BotDecisionRunner;
use MetPoker\Domain\Bot\Profile\BotDifficulty;
use MetPoker\Domain\Bot\Profile\BotPersonality;
use MetPoker\Domain\Bot\Profile\BotProfile;
use MetPoker\Domain\Bot\Strategy\RuleBasedBotStrategy;
use MetPoker\Domain\Poker\Betting\ActionType;
use MetPoker\Domain\Poker\Contracts\RandomSource;
use MetPoker\Domain\Poker\Game\PokerHand;
use MetPoker\Domain\Poker\Table\Seat;
use MetPoker\Tests\Support\DeckFactory;
use MetPoker\Tests\Support\HandDriver;
use MetPoker\Tests\Support\SeededRandomSource;
use PHPUnit\Framework\TestCase;

final class BotStrategyPolicyTest extends TestCase
{
    public function testHardAvoidsExpensiveRiverCallThatEasyAccepts(): void
    {
        $factory = new BotDecisionContextFactory();
        $runner = new BotDecisionRunner();
        $strategy = new RuleBasedBotStrategy();
        $results = [];
        foreach (BotDifficulty::cases() as $difficulty) {
            foreach ([100, 800] as $price) {
                $hand = $this->riverWithPrice($price);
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

    private function riverWithPrice(int $price): PokerHand
    {
        $deck = DeckFactory::withTop(['7S', '9H', '8H', 'TD', '3C', 'QS', '9C', '5D', '3D', '4C', '6D', '2H']);
        $hand = PokerHand::start('river-price', [new Seat('hero', 2, 2_000), new Seat('opponent', 9, 2_000)], 2, 50, 100, $deck);
        HandDriver::act($hand, ActionType::Call);
        for ($n = 0; $n < 5; ++$n) {
            HandDriver::act($hand, ActionType::Check);
        }
        HandDriver::act($hand, ActionType::Bet, $price);
        return $hand;
    }
}
