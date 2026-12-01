<?php

declare(strict_types=1);

namespace MetPoker\Tests\Unit;

use MetPoker\Domain\Bot\BuyIn\RebuyOutcome;
use MetPoker\Domain\Bot\BuyIn\RebuyPlan;
use MetPoker\Domain\Bot\Profile\BotDifficulty;
use MetPoker\Domain\Bot\Profile\BotPersonality;
use MetPoker\Domain\Bot\Profile\BotProfile;
use MetPoker\Domain\Bot\Profile\BotStrategyParameters;
use MetPoker\Domain\Bot\Profile\BotTemplateCatalog;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class BotProfileTest extends TestCase
{
    public static function profiles(): iterable
    {
        foreach (BotPersonality::cases() as $personality) {
            foreach (BotDifficulty::cases() as $difficulty) {
                yield $personality->value . '/' . $difficulty->value => [$personality, $difficulty];
            }
        }
    }

    #[DataProvider('profiles')]
    public function testEighteenCombinationsKeepIndependentBoundedSettings(
        BotPersonality $personality,
        BotDifficulty $difficulty,
    ): void {
        $profile = BotProfile::defaults($personality, $difficulty);
        self::assertSame($personality, $profile->personality);
        self::assertSame($difficulty, $profile->difficulty);
        self::assertEquals(BotProfile::defaults($personality, BotDifficulty::Easy)->parameters, $profile->parameters);
        self::assertEquals(BotProfile::defaults(BotPersonality::Balanced, $difficulty)->tuning, $profile->tuning);
        foreach (get_object_vars($profile->parameters) as $value) {
            self::assertGreaterThanOrEqual(0.0, $value);
            self::assertLessThanOrEqual(1.0, $value);
        }
        self::assertGreaterThanOrEqual(0.25, $profile->parameters->potFraction);
        self::assertSame(match ($difficulty) {
            BotDifficulty::Easy => 0,
            BotDifficulty::Normal => 8,
            BotDifficulty::Hard => 20,
        }, $profile->tuning->equitySamples);
    }

    public function testDefaultsDifferByPersonalityAndAreImmutable(): void
    {
        $tight = BotProfile::defaults(BotPersonality::TightPassive, BotDifficulty::Hard);
        $loose = BotProfile::defaults(BotPersonality::LooseAggressive, BotDifficulty::Easy);
        self::assertGreaterThan($loose->parameters->entryThreshold, $tight->parameters->entryThreshold);
        self::assertLessThan($loose->parameters->aggression, $tight->parameters->aggression);
        $this->expectException(\Error::class);
        $tight->parameters->bluff = 1.0;
    }

    public static function invalidValues(): iterable
    {
        yield 'negative' => [-0.01, 0.5];
        yield 'over one' => [1.01, 0.5];
        yield 'nonnumeric float' => [NAN, 0.5];
        yield 'infinite' => [INF, 0.5];
        yield 'undersized pot fraction' => [0.5, 0.24];
    }

    #[DataProvider('invalidValues')]
    public function testInvalidStrategyConfigurationIsRejected(float $entry, float $fraction): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new BotStrategyParameters($entry, 0.5, 0.5, 0.5, 0.5, 0.5, 0.5, 0.5, $fraction);
    }

    public function testDisplayRosterAndPrivatePersonalityAssignmentAreSeparate(): void
    {
        $templates = BotTemplateCatalog::displayTemplates();
        self::assertCount(12, $templates);
        self::assertCount(12, array_unique(array_column($templates, 'name')));
        $mapping = [];
        foreach (array_keys($templates) as $index => $slot) {
            $mapping[$slot] = BotPersonality::cases()[$index % 6];
            self::assertSame(['name', 'avatar', 'difficulty'], array_keys($templates[$slot]));
        }
        $profiles = BotTemplateCatalog::profiles($mapping);
        self::assertCount(12, $profiles);
        foreach (BotPersonality::cases() as $personality) {
            self::assertCount(2, array_filter($profiles, static fn (BotProfile $profile): bool => $profile->personality === $personality));
        }
        foreach ($profiles as $slot => $profile) {
            self::assertSame($templates[$slot]['difficulty'], $profile->difficulty);
        }

        $mapping['slot-01'] = BotPersonality::Bluffer;
        $this->expectException(\InvalidArgumentException::class);
        BotTemplateCatalog::profiles($mapping);
    }

    public static function walletCases(): iterable
    {
        yield 'default' => [0, 15_000, RebuyOutcome::WalletBuyIn, 10_000];
        yield 'below default' => [0, 6_000, RebuyOutcome::WalletBuyIn, 6_000];
        yield 'exact minimum' => [0, 2_000, RebuyOutcome::WalletBuyIn, 2_000];
        yield 'below minimum' => [0, 1_999, RebuyOutcome::Leave, 0];
        yield 'positive stack' => [1, 100_000, RebuyOutcome::KeepStack, 0];
    }

    #[DataProvider('walletCases')]
    public function testOrdinaryRebuyPlans(int $stack, int $balance, RebuyOutcome $expected, int $chips): void
    {
        $plan = RebuyPlan::ordinary($stack, $balance, 2_000, 10_000, 10_000);
        self::assertSame($expected, $plan->outcome);
        self::assertSame($chips, $plan->chips);
    }

    public function testPracticeRefillUsesOnlyTemporaryConfiguration(): void
    {
        $plan = RebuyPlan::practice(0, 3_000);
        self::assertSame(RebuyOutcome::TemporaryRefill, $plan->outcome);
        self::assertSame(3_000, $plan->chips);
        self::assertSame(RebuyOutcome::KeepStack, RebuyPlan::practice(12, 3_000)->outcome);
        $this->expectException(\InvalidArgumentException::class);
        RebuyPlan::ordinary(0, 10_000, 2_000, 11_000, 10_000);
    }
}
