<?php

declare(strict_types=1);

namespace MetPoker\Tests\Simulation;

use MetPoker\Tests\BotSimulation\BotSimulation;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('simulation')]
final class BotSimulationTest extends TestCase
{
    public function testDefaultBotProfilesPlayReproducibleHandsWithoutFallbacksOrLeaks(): void
    {
        $simulation = new BotSimulation();
        $report = $simulation->play(24, 20_261_201);
        $replay = $simulation->play(24, 20_261_201);

        self::assertSame(24, $report['hands']);
        self::assertSame(array_fill_keys(range(2, 9), 3), $report['table_size_hands']);
        self::assertCount(18, $report['by_combination']);
        self::assertSame($report['outcomes'], $replay['outcomes']);
        self::assertSame($report['aggregate']['decisions'], $replay['aggregate']['decisions']);
        self::assertSame($report['aggregate']['monte_carlo_samples'], $replay['aggregate']['monte_carlo_samples']);
        self::assertGreaterThan(0, $report['aggregate']['decisions']);
        self::assertGreaterThan(0, $report['aggregate']['monte_carlo_samples']);
        self::assertGreaterThan(0, $report['outcomes']['illegal_commands_injected']);
        self::assertSame($report['outcomes']['illegal_commands_injected'], $report['outcomes']['illegal_commands_rejected']);
        foreach (['illegal_commands_accepted', 'raw_invalid_strategy_decisions', 'normal_fallbacks', 'chip_drift',
            'repeated_cards', 'repeat_awards', 'non_termination', 'hidden_information'] as $key) {
            self::assertSame(0, $report['outcomes'][$key], $key);
        }
    }

    public function testMatchedPublicPositionsDistinguishPersonalitiesAcrossTwoSeeds(): void
    {
        $report = (new BotSimulation())->comparePersonalities(20_261_201);
        self::assertSame([20_261_201, 20_261_202], $report['seeds']);
        self::assertCount(6, $report['by_personality']);
        $matched = $report['by_personality'];
        foreach ($matched as $profile) {
            self::assertSame(192, $profile['decisions']);
            self::assertSame($matched['balanced']['first_preflop_decisions'], $profile['first_preflop_decisions']);
            self::assertSame($matched['balanced']['postflop_aggression_opportunities'], $profile['postflop_aggression_opportunities']);
            self::assertSame($matched['balanced']['clear_bluff_candidates'], $profile['clear_bluff_candidates']);
        }
        self::assertGreaterThan(0, $matched['balanced']['clear_bluff_candidates']);
        foreach ($report['observations'] as $rule => $passed) {
            self::assertTrue($passed, $rule);
        }
    }
}
